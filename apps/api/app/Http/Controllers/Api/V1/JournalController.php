<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Books;
use App\Support\Accounting\Ledger;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Money\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/** Journal entries and the general ledger. Entries are added and reversed, never edited. */
final class JournalController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Ledger $ledger,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request, string $id): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        $data = $request->validate(['account_id' => ['nullable', 'uuid'], 'property_id' => ['nullable', 'uuid']]);
        $query = DB::table('journal_entries as e')->where('e.organisation_id', $this->context->organisationId())
            ->where('e.books_id', $books->id)->orderByDesc('e.entry_date')->orderByDesc('e.number');
        foreach (['account_id', 'property_id'] as $filter) {
            if (! empty($data[$filter])) {
                $query->whereExists(fn ($q) => $q->from('journal_lines as l')->whereColumn('l.entry_id', 'e.id')
                    ->where("l.{$filter}", $data[$filter]));
            }
        }
        $page = $query->select('e.*')->paginate(25);
        $page->through(fn (object $entry) => $this->present($books, $entry));

        return response()->json($page);
    }

    /** A manual journal. The Idempotency-Key header makes a repeated request harmless. */
    public function store(Request $request, string $id): JsonResponse
    {
        $books = Books::query()->lockForUpdate()->findOrFail($id);
        $organisation = $this->context->organisationId();
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'An Idempotency-Key header holding a UUID is required.');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.account_id' => ['bail', 'required', 'uuid', Rule::exists('accounts', 'id')
                ->where('organisation_id', $organisation)->where('books_id', $books->id)->whereNull('archived_at')],
            'lines.*.side' => ['required', Rule::in(['debit', 'credit'])],
            'lines.*.amount' => ['required', 'string', 'max:24'],
            'lines.*.property_id' => ['bail', 'nullable', 'uuid', Rule::exists('properties', 'id')
                ->where('organisation_id', $organisation)->where('legal_entity_id', $books->legal_entity_id)],
        ]);
        $hash = hash('sha256', (string) json_encode($data));
        $posted = DB::table('journal_entries')->where('organisation_id', $organisation)->where('books_id', $books->id)
            ->where('source_type', 'manual')->where('source_id', $key)->first();
        if ($posted !== null) {
            abort_unless($posted->request_hash === $hash, 409, 'This key was already used for a different entry.');

            return response()->json(['data' => $this->present($books, $posted)]);
        }

        $lines = [];
        foreach ($data['lines'] as $index => $line) {
            try {
                $amount = Money::parse((string) $line['amount'], $data['currency'])->amount;
            } catch (InvalidArgumentException|OverflowException) {
                $amount = 0;
            }
            if ($amount <= 0) {
                throw ValidationException::withMessages(["lines.{$index}.amount" => "Enter an amount in {$data['currency']} above zero."]);
            }
            $lines[] = ['account_id' => (string) $line['account_id'], 'property_id' => $line['property_id'] ?? null,
                'amount' => $line['side'] === 'debit' ? $amount : -$amount, 'currency' => (string) $data['currency']];
        }
        $entry = $this->ledger->post($books, $data['date'], $data['description'], $lines,
            ['type' => 'manual', 'id' => $key, 'event' => 'entry', 'hash' => $hash], (string) $request->user()?->getAuthIdentifier());
        $this->log($request, 'journal.posted', $entry, ['description' => $data['description']]);

        return response()->json(['data' => $this->present($books, $this->entry($books, $entry))], 201);
    }

    public function reverse(Request $request, string $id, string $entryId): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        // An entry made by an invoice or payment is corrected there, so both stay in step.
        abort_unless($this->entry($books, $entryId)->source_type === 'manual', 409,
            'Correct this entry from the invoice or payment that made it.');
        $reversal = $this->ledger->reverse($books, $entryId, $data['date'], $data['reason'], (string) $request->user()?->getAuthIdentifier());
        $this->log($request, 'journal.reversed', $entryId, $data);

        return response()->json(['data' => $this->present($books, $this->entry($books, $reversal))], 201);
    }

    private function entry(Books $books, string $id): object
    {
        $entry = DB::table('journal_entries')->where('organisation_id', $this->context->organisationId())
            ->where('books_id', $books->id)->where('id', $id)->first();
        abort_if($entry === null, 404);

        return $entry;
    }

    /** @return array<string, mixed> */
    private function present(Books $books, object $entry): array
    {
        /** @var \stdClass $entry */
        $organisation = $this->context->organisationId();
        $lines = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.organisation_id', $organisation)->where('l.entry_id', $entry->id)
            ->orderByDesc('l.amount')->orderBy('a.code')->get(['l.*', 'a.code', 'a.name']);

        return [
            'id' => $entry->id,
            'number' => sprintf('%s-%06d', $books->journal_prefix, $entry->number),
            'date' => $entry->entry_date, 'description' => $entry->description, 'source' => $entry->source_type,
            'reversal_of' => $entry->reversal_of, 'reason' => $entry->reason,
            'reversed' => DB::table('journal_entries')->where('organisation_id', $organisation)->where('reversal_of', $entry->id)->exists(),
            'lines' => $lines->map(fn (object $line) => [
                'account_id' => $line->account_id, 'account' => "{$line->code} {$line->name}",
                // An exchange difference has no amount in its own currency, only in base.
                'side' => ((int) $line->amount ?: (int) $line->base_amount) > 0 ? 'debit' : 'credit',
                'amount' => ['amount' => abs((int) $line->amount), 'currency' => $line->currency],
                'base' => ['amount' => abs((int) $line->base_amount), 'currency' => $books->base_currency],
            ]),
        ];
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, string $entryId, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'journal_entry', $entryId, after: $after);
    }
}
