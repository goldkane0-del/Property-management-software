<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Books;
use App\Models\LegalEntity;
use App\Support\Accounting\Chart;
use App\Support\Accounting\Ledger;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Setting up a legal entity's books: profile, chart of accounts, mappings and posting rules. */
final class BooksController
{
    private const BEGINNING = '1970-01-01';

    public function __construct(
        private readonly TenantContext $context,
        private readonly Ledger $ledger,
        private readonly Audit $audit,
    ) {}

    /** Every legal entity, with its books if they have been set up. */
    public function index(): JsonResponse
    {
        $books = Books::query()->get()->keyBy('legal_entity_id');

        return response()->json(['data' => LegalEntity::query()->orderBy('name')->get()->map(fn (LegalEntity $entity) => [
            'legal_entity_id' => $entity->id, 'name' => $entity->name,
            'books' => ($found = $books->get($entity->id)) ? $this->present($found) : null,
        ])]);
    }

    /** Creates the books with the generic chart, which can then be changed. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['legal_entity_id' => ['required', 'uuid']]);
        $entity = LegalEntity::query()->lockForUpdate()->findOrFail($data['legal_entity_id']);
        abort_if(Books::query()->where('legal_entity_id', $entity->id)->exists(), 409, 'These books are already set up.');
        $books = Books::create(['legal_entity_id' => $entity->id, 'base_currency' => $entity->base_currency]);
        $books->refresh();
        foreach (Chart::ROLES as $role => [$code, $name, $type]) {
            $account = $this->insert('accounts', $books, ['code' => $code, 'name' => $name, 'type' => $type]);
            $this->insert('account_mappings', $books, ['role' => $role, 'account_id' => $account, 'effective_from' => self::BEGINNING]);
        }
        $this->log($request, 'books.created', $books, ['base_currency' => $books->base_currency]);

        return response()->json(['data' => $this->present($books)], 201);
    }

    public function show(string $id): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        $today = now()->toDateString();
        $organisation = $this->context->organisationId();
        $balances = DB::table('journal_lines')->where('organisation_id', $organisation)
            ->groupBy('account_id')->selectRaw('account_id, sum(base_amount) as total')->pluck('total', 'account_id');
        $accounts = DB::table('accounts')->where('organisation_id', $organisation)->where('books_id', $books->id)
            ->orderBy('code')->get()->map(fn (object $a) => [
                'id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type,
                'archived' => $a->archived_at !== null,
                // Debits less credits, in the base currency: the trial balance.
                'balance' => ['amount' => (int) ($balances[$a->id] ?? 0), 'currency' => $books->base_currency],
            ]);

        return response()->json(['data' => $this->present($books) + [
            'accounts' => $accounts,
            'mappings' => collect(array_keys(Chart::ROLES))->map(fn (string $role) => [
                'role' => $role, 'account_id' => $this->ledger->account($books, $role, $today),
            ]),
            'rules' => collect(array_keys(Chart::RULES))->map(function (string $event) use ($books, $today) {
                [$debit, $credit] = $this->ledger->rule($books, $event, $today);

                return ['event' => $event, 'debit_role' => $debit, 'credit_role' => $credit];
            }),
        ]]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        $data = $request->validate([
            'fiscal_year_start_month' => ['required', 'integer', 'between:1,12'],
            'rounding' => ['required', Rule::in(['half_up', 'half_even'])],
            'journal_prefix' => ['required', 'alpha_num', 'max:8'],
            'two_person_distributions' => ['sometimes', 'boolean'],
            'allow_negative_owner_funds' => ['sometimes', 'boolean'],
        ]);
        $books->update($data);
        $this->log($request, 'books.updated', $books, $data);

        return response()->json(['data' => $this->present($books)]);
    }

    public function storeAccount(Request $request, string $id): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        $data = $request->validate([
            'code' => ['required', 'alpha_dash', 'max:16', Rule::unique('accounts', 'code')
                ->where('organisation_id', $this->context->organisationId())->where('books_id', $books->id)],
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
        ]);
        $account = $this->insert('accounts', $books, $data);
        $this->log($request, 'account.created', $books, $data);

        return response()->json(['data' => ['id' => $account]], 201);
    }

    public function updateAccount(Request $request, string $id, string $accountId): JsonResponse
    {
        $books = Books::query()->lockForUpdate()->findOrFail($id);
        $account = $this->row('accounts', $books)->where('id', $accountId)->first();
        abort_if($account === null, 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'archived' => ['required', 'boolean']]);
        if ($data['archived']) {
            abort_if($this->row('account_mappings', $books)->where('account_id', $accountId)->exists(), 409,
                'This account is used by the posting setup.');
            abort_if((int) DB::table('journal_lines')->where('account_id', $accountId)->sum('base_amount') !== 0, 409,
                'This account still has a balance.');
        }
        $this->row('accounts', $books)->where('id', $accountId)->update([
            'name' => $data['name'], 'updated_at' => now(),
            'archived_at' => $data['archived'] ? ($account->archived_at ?? now()) : null,
        ]);
        $this->log($request, 'account.updated', $books, ['code' => $account->code] + $data);

        return response()->json(null, 204);
    }

    /** Points a role at another account from a date. */
    public function setMapping(Request $request, string $id): JsonResponse
    {
        $books = Books::query()->lockForUpdate()->findOrFail($id);
        $data = $request->validate([
            'role' => ['required', Rule::in(array_keys(Chart::ROLES))],
            'account_id' => ['bail', 'required', 'uuid', Rule::exists('accounts', 'id')
                ->where('organisation_id', $this->context->organisationId())->where('books_id', $books->id)->whereNull('archived_at')],
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ]);
        $this->version('account_mappings', $books, ['role' => $data['role'], 'effective_from' => $data['effective_from']],
            ['account_id' => $data['account_id']]);
        $this->log($request, 'mapping.changed', $books, $data);

        return response()->json(null, 204);
    }

    public function setRule(Request $request, string $id): JsonResponse
    {
        $books = Books::query()->lockForUpdate()->findOrFail($id);
        $data = $request->validate([
            'event' => ['required', Rule::in(array_keys(Chart::RULES))],
            'debit_role' => ['required', 'different:credit_role', Rule::in(array_keys(Chart::ROLES))],
            'credit_role' => ['required', Rule::in(array_keys(Chart::ROLES))],
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ]);
        $this->version('posting_rules', $books, ['event' => $data['event'], 'effective_from' => $data['effective_from']],
            ['debit_role' => $data['debit_role'], 'credit_role' => $data['credit_role']]);
        $this->log($request, 'posting_rule.changed', $books, $data);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function present(Books $books): array
    {
        return $books->only(['id', 'legal_entity_id', 'base_currency', 'fiscal_year_start_month', 'rounding', 'journal_prefix'])
            + ['two_person_distributions' => (bool) $books->two_person_distributions,
                'allow_negative_owner_funds' => (bool) $books->allow_negative_owner_funds];
    }

    private function row(string $table, Books $books): Builder
    {
        return DB::table($table)->where('organisation_id', $this->context->organisationId())->where('books_id', $books->id);
    }

    /** @param array<string, mixed> $values */
    private function insert(string $table, Books $books, array $values): string
    {
        $id = (string) Str::uuid7();
        DB::table($table)->insert($values + ['id' => $id, 'organisation_id' => $this->context->organisationId(),
            'books_id' => $books->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    private function version(string $table, Books $books, array $key, array $values): void
    {
        $existing = $this->row($table, $books)->where($key);
        if ($existing->exists()) {
            $existing->update($values + ['updated_at' => now()]);

            return;
        }
        $this->insert($table, $books, $key + $values);
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, Books $books, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'books', $books->id, after: $after);
    }
}
