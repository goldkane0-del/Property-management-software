<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\HandlesMoney;
use App\Models\Books;
use App\Models\Property;
use App\Support\Accounting\Conversion;
use App\Support\Accounting\Ledger;
use App\Support\Accounting\TaxCalculator;
use App\Support\Audit\Audit;
use App\Support\Banking\Funds;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Charges each agreement's fee for a month to the owner's money, and moves fees out of trust. */
final class ManagementFeeController
{
    use HandlesMoney;

    public function __construct(private readonly Funds $funds, private readonly Ledger $ledger, private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['books_id' => ['required', 'uuid']]);
        $books = Books::query()->findOrFail($data['books_id']);
        $fees = $this->funds->table('management_fees')->where('books_id', $books->id)->orderByDesc('month')->orderByDesc('management_fees.id')->limit(100)->get();
        $names = Property::query()->whereIn('id', $fees->pluck('property_id'))->pluck('name', 'id');

        return response()->json(['data' => [
            'fees' => $fees->map(fn (\stdClass $fee) => [
                'id' => $fee->id, 'property' => (string) ($names[$fee->property_id] ?? ''), 'month' => substr((string) $fee->month, 0, 7),
                'fee' => $this->money($fee->amount, $fee->currency), 'tax' => $this->money($fee->tax, $fee->currency),
                'reversed' => $fee->reversed_at !== null,
            ]),
            'not_moved' => array_values(array_filter(array_map(
                fn (string $currency) => $this->money($this->funds->feesNotMoved($books, $currency), $currency),
                $this->funds->currencies($books)), fn (array $money) => $money['amount'] !== 0)),
        ]]);
    }

    /** Charges a month. Running it again charges nothing already charged. */
    public function run(Request $request): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'],
            'month' => ['required', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')],
            'tax_code_id' => ['nullable', 'uuid'],
        ]);
        $books = $this->books($data['books_id']);
        $start = CarbonImmutable::parse($data['month'].'-01');
        $from = $start->toDateString();
        $to = $start->endOfMonth()->toDateString();
        $date = min($to, now()->toDateString());
        $tax = empty($data['tax_code_id']) ? null : $this->taxCode($books, $data['tax_code_id'], $date);
        $properties = Property::query()->where('legal_entity_id', $books->legal_entity_id)->pluck('id');
        $agreements = $this->funds->table('management_agreements')->whereIn('property_id', $properties)
            ->where('starts_on', '<=', $to)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $from))->get();
        $created = 0;
        foreach ($agreements as $agreement) {
            foreach ($this->basis($agreement, $from, $to) as $currency => [$basis, $amount]) {
                if ($amount <= 0 || $this->funds->table('management_fees')->where('agreement_id', $agreement->id)
                    ->where('month', $from)->where('currency', $currency)->whereNull('reversed_at')->exists()) {
                    continue;
                }
                $this->charge($books, $agreement, $currency, $from, $date, $basis, $amount, $tax, $this->user($request));
                $created++;
            }
        }
        $this->audit->record($this->user($request), 'fees.charged', 'books', $books->id, after: $data + ['created' => $created]);

        return response()->json(['data' => ['created' => $created]]);
    }

    public function reverse(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $find = fn () => $this->funds->table('management_fees')->where('id', $id)->first() ?? abort(404);
        $books = $this->books((string) $find()->books_id);
        $fee = $find();
        abort_if($fee->reversed_at !== null, 409, 'This fee was already reversed.');
        abort_if($this->funds->feesNotMoved($books, $fee->currency) < (int) $fee->amount + (int) $fee->tax, 409,
            'This fee has already been moved out of trust.');
        $entry = $this->funds->table('journal_entries')->where('source_type', 'management_fee')->where('source_id', $id)->first();
        abort_if($entry === null, 404);
        $this->ledger->reverse($books, (string) $entry->id, max(now()->toDateString(), (string) $entry->entry_date), $data['reason'], $this->user($request));
        $this->funds->table('management_fees')->where('id', $id)->update(['reversed_at' => now(), 'updated_at' => now()]);
        $this->audit->record($this->user($request), 'fee.reversed', 'management_fee', $id, after: $data);

        return response()->json(null, 204);
    }

    /** Moves charged fees from the trust bank to the company's own. */
    public function transfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'], 'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'string', 'max:24'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $books = $this->books($data['books_id']);
        [$key, $hash, $earlier] = $this->repeat($request, 'fee_transfers', $data);
        if ($earlier !== null) {
            return response()->json(null, 200);
        }
        $currency = $data['currency'];
        $amount = $this->amount('amount', $data['amount'], $currency);
        if ($amount > $this->funds->feesNotMoved($books, $currency)) {
            throw ValidationException::withMessages(['amount' => 'This is more than the fees still in trust.']);
        }
        $base = $this->funds->carried($books, 'trust_bank', $currency, $amount);
        $id = $this->funds->insert('fee_transfers', ['books_id' => $books->id, 'dated_on' => $data['date'], 'currency' => $currency,
            'amount' => $amount, 'base_amount' => $base, 'request_key' => $key, 'request_hash' => $hash, 'created_by' => $this->user($request)]);
        [$debit, $credit] = $this->ledger->rule($books, 'managed.fee_transfer', $data['date']);
        $line = ['currency' => $currency, 'rate' => number_format($base / $amount, 10, '.', '')];
        $this->ledger->post($books, $data['date'], 'Management fees moved out of trust', [
            ['account_id' => $this->ledger->account($books, $debit, $data['date']), 'amount' => $amount, 'base_amount' => $base] + $line,
            ['account_id' => $this->ledger->account($books, $credit, $data['date']), 'amount' => -$amount, 'base_amount' => -$base] + $line,
        ], ['type' => 'fee_transfer', 'id' => $id, 'event' => 'managed.fee_transfer'], $this->user($request));
        $this->audit->record($this->user($request), 'fees.moved', 'books', $books->id, after: $data);

        return response()->json(null, 201);
    }

    /** @return array<string, array{int, int}> Currency => [what the fee is worked out on, the fee]. */
    private function basis(\stdClass $agreement, string $from, string $to): array
    {
        if ($agreement->fee_basis === 'flat_monthly') {
            return [(string) $agreement->currency => [0, (int) $agreement->fee_amount]];
        }
        if ($agreement->fee_basis === 'per_unit_monthly') {
            $units = $this->funds->table('units')->where('property_id', $agreement->property_id)->count();

            return [(string) $agreement->currency => [$units, $units * (int) $agreement->fee_amount]];
        }
        $rent = $this->funds->table('invoices')->where('invoices.property_id', $agreement->property_id)
            ->where('invoices.kind', 'rent')->where('invoices.managed', true);
        if ($agreement->fee_basis === 'rent_collected') {
            $rows = $rent->join('payment_allocations as a', 'a.invoice_id', '=', 'invoices.id')
                ->whereBetween('a.allocated_on', [$from, $to])
                ->whereNotExists(fn ($q) => $q->from('payment_reversals as r')->whereColumn('r.payment_id', 'a.payment_id'))
                ->groupBy('invoices.currency')->selectRaw('invoices.currency, sum(a.amount) as total')->get();
        } else {
            $rows = $rent->whereBetween('invoices.issued_on', [$from, $to])->groupBy('invoices.currency')
                ->selectRaw('invoices.currency, sum(invoices.amount - coalesce((select sum(c.amount) from credit_notes c where c.invoice_id = invoices.id), 0)) as total')->get();
        }
        $result = [];
        foreach ($rows as $row) {
            /** @var \stdClass $row */
            $basis = (int) $row->total;
            $result[(string) $row->currency] = [$basis, intdiv($basis * (int) $agreement->fee_rate_bps + 5000, 10000)];
        }

        return $result;
    }

    /** @return array{code: string, kind: string, rate_bps: int, inclusive: bool, compound: bool} */
    private function taxCode(Books $books, string $id, string $date): array
    {
        $code = $this->funds->table('tax_codes')->where('books_id', $books->id)->where('id', $id)->first();
        abort_if($code === null, 404);
        $rate = $this->funds->table('tax_rates')->where('tax_code_id', $id)->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')->value('rate_bps');
        if ($rate === null || in_array($code->kind, ['withholding', 'reverse_charge'], true)) {
            throw ValidationException::withMessages(['tax_code_id' => 'This tax code cannot be used on fees yet.']);
        }

        return ['code' => (string) $code->code, 'kind' => (string) $code->kind, 'rate_bps' => (int) $rate,
            'inclusive' => (bool) $code->inclusive, 'compound' => false];
    }

    /** @param array{code: string, kind: string, rate_bps: int, inclusive: bool, compound: bool}|null $tax */
    private function charge(Books $books, \stdClass $agreement, string $currency, string $month, string $date, int $basis, int $amount, ?array $tax, string $user): void
    {
        $net = $amount;
        $levy = 0;
        if ($tax !== null) {
            $result = TaxCalculator::calculate(Money::ofMinor($amount, $currency), [$tax]);
            $net = $result['net']->amount;
            $levy = $result['gross']->amount - $net;
        }
        $rate = $this->ledger->rate($books, $currency, $date);
        $convert = fn (int $value) => Conversion::toBase($value, $currency, $books->base_currency, $rate, $books->rounding);
        $base = $convert($net + $levy);
        $levyBase = $levy === 0 ? 0 : $convert($levy);
        $id = $this->funds->insert('management_fees', ['books_id' => $books->id, 'agreement_id' => $agreement->id,
            'property_id' => $agreement->property_id, 'month' => $month, 'dated_on' => $date, 'currency' => $currency,
            'basis_amount' => $basis, 'amount' => $net, 'tax' => $levy, 'base_amount' => $base, 'created_by' => $user]);
        [$debit, $credit] = $this->ledger->rule($books, 'managed.management_fee', $date);
        $line = ['currency' => $currency, 'rate' => $rate, 'property_id' => $agreement->property_id];
        $lines = [
            ['account_id' => $this->ledger->account($books, $debit, $date), 'amount' => $net + $levy, 'base_amount' => $base] + $line,
            ['account_id' => $this->ledger->account($books, $credit, $date), 'amount' => -$net, 'base_amount' => -($base - $levyBase)] + $line,
        ];
        if ($levy !== 0) {
            $lines[] = ['account_id' => $this->ledger->account($books, 'tax_payable', $date), 'amount' => -$levy, 'base_amount' => -$levyBase] + $line;
        }
        $this->ledger->post($books, $date, 'Management fee '.substr($month, 0, 7), $lines,
            ['type' => 'management_fee', 'id' => $id, 'event' => 'managed.management_fee'], $user);
    }
}
