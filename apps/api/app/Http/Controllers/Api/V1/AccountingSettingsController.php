<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Books;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Money\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Accounting periods, exchange rates and tax codes. */
final class AccountingSettingsController
{
    public function __construct(private readonly TenantContext $context, private readonly Audit $audit) {}

    public function periods(string $id): JsonResponse
    {
        $books = Books::query()->findOrFail($id);

        return response()->json(['data' => $this->table('accounting_periods')->where('books_id', $books->id)
            ->orderByDesc('starts_on')->get(['id', 'starts_on', 'ends_on', 'status'])]);
    }

    /** Creates the twelve monthly periods of a fiscal year, named by the year it starts in. */
    public function storeYear(Request $request, string $id): JsonResponse
    {
        $books = Books::query()->lockForUpdate()->findOrFail($id);
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2200']]);
        $first = CarbonImmutable::create((int) $data['year'], $books->fiscal_year_start_month, 1);
        abort_if($first === null, 422);
        $last = $first->addYear()->subDay()->toDateString();
        abort_if($this->table('accounting_periods')->where('books_id', $books->id)
            ->where('starts_on', '<=', $last)->where('ends_on', '>=', $first->toDateString())->exists(),
            409, 'Periods already cover part of that year.');
        for ($month = 0; $month < 12; $month++) {
            $start = $first->addMonths($month);
            $this->insert('accounting_periods', ['books_id' => $books->id, 'starts_on' => $start->toDateString(),
                'ends_on' => $start->endOfMonth()->toDateString(), 'status' => 'open']);
        }
        $this->log($request, 'periods.created', 'books', $books->id, $data);

        return response()->json(null, 201);
    }

    public function setPeriod(Request $request, string $id, string $periodId): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        $data = $request->validate(['status' => ['required', Rule::in(['open', 'closed'])]]);
        $period = $this->table('accounting_periods')->where('books_id', $books->id)->where('id', $periodId);
        abort_unless($period->lockForUpdate()->exists(), 404);
        $period->update(['status' => $data['status'], 'updated_at' => now()]);
        $this->log($request, "period.{$data['status']}", 'accounting_period', $periodId, $data);

        return response()->json(null, 204);
    }

    public function rates(): JsonResponse
    {
        return response()->json(['data' => $this->table('exchange_rates')->orderByDesc('rate_date')->orderByDesc('created_at')
            ->limit(100)->get(['id', 'from_currency', 'to_currency', 'rate_date', 'type', 'rate', 'source'])]);
    }

    /** A rate is never overwritten: a correction is another rate with its own source. */
    public function storeRate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_currency' => ['required', 'string', 'size:3', 'different:to_currency'],
            'to_currency' => ['required', 'string', 'size:3'],
            'rate_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'],
            'type' => ['required', Rule::in(['spot', 'closing', 'average'])],
            'rate' => ['required', 'string', 'regex:/^\d{1,10}(\.\d{1,10})?$/', 'gt:0'],
            'source' => ['required', 'string', 'max:64'],
        ]);
        foreach (['from_currency', 'to_currency'] as $field) {
            try {
                Currency::of($data[$field]);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([$field => 'Unknown currency code.']);
            }
        }
        abort_if($this->table('exchange_rates')->where(collect($data)->except('rate')->all())->exists(), 409,
            'That source already gave a rate for this day. Use another source name for a correction.');
        $id = $this->insert('exchange_rates', $data);
        $this->log($request, 'rate.added', 'exchange_rate', $id, $data);

        return response()->json(null, 201);
    }

    public function taxCodes(string $id): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        $rates = $this->table('tax_rates')->orderByDesc('effective_from')->get();
        $codes = [];
        foreach ($this->table('tax_codes')->where('books_id', $books->id)->orderBy('code')->get() as $code) {
            $own = [];
            foreach ($rates->where('tax_code_id', $code->id) as $rate) {
                $own[] = ['rate_bps' => (int) $rate->rate_bps, 'effective_from' => $rate->effective_from];
            }
            $codes[] = ['id' => $code->id, 'code' => $code->code, 'name' => $code->name, 'kind' => $code->kind,
                'inclusive' => (bool) $code->inclusive, 'compound' => (bool) $code->compound, 'rates' => $own];
        }

        return response()->json(['data' => $codes]);
    }

    public function storeTaxCode(Request $request, string $id): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        $data = $request->validate([
            'code' => ['required', 'alpha_dash', 'max:16', Rule::unique('tax_codes', 'code')
                ->where('organisation_id', $this->context->organisationId())->where('books_id', $books->id)],
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::in(['standard', 'zero', 'exempt', 'withholding', 'reverse_charge'])],
            'inclusive' => ['required', 'boolean'],
            'compound' => ['required', 'boolean'],
        ]);
        $code = $this->insert('tax_codes', $data + ['books_id' => $books->id]);
        $this->log($request, 'tax_code.created', 'tax_code', $code, $data);

        return response()->json(null, 201);
    }

    public function storeTaxRate(Request $request, string $id, string $codeId): JsonResponse
    {
        $books = Books::query()->findOrFail($id);
        abort_unless($this->table('tax_codes')->where('books_id', $books->id)->where('id', $codeId)->lockForUpdate()->exists(), 404);
        $data = $request->validate([
            'rate' => ['required', 'string', 'regex:/^\d{1,2}(\.\d{1,2})?$/'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ]);
        abort_if($this->table('tax_rates')->where('tax_code_id', $codeId)->where('effective_from', $data['effective_from'])->exists(),
            409, 'A rate already starts on that date.');
        $this->insert('tax_rates', ['tax_code_id' => $codeId, 'effective_from' => $data['effective_from'],
            'rate_bps' => (int) bcmul($data['rate'], '100', 0)]);
        $this->log($request, 'tax_rate.added', 'tax_code', $codeId, $data);

        return response()->json(null, 201);
    }

    private function table(string $name): Builder
    {
        return DB::table($name)->where('organisation_id', $this->context->organisationId());
    }

    /** @param array<string, mixed> $values */
    private function insert(string $table, array $values): string
    {
        $id = (string) Str::uuid7();
        DB::table($table)->insert($values + ['id' => $id, 'organisation_id' => $this->context->organisationId(),
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, string $type, string $id, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, $type, $id, after: $after);
    }
}
