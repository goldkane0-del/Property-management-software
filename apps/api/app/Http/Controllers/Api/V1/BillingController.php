<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Books;
use App\Models\Lease;
use App\Support\Access\PropertyScope;
use App\Support\Accounting\TaxCalculator;
use App\Support\Audit\Audit;
use App\Support\Billing\Billing;
use App\Support\Leasing\Schedule;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/** Invoices, billing runs and credit notes. Staff see those of the properties in their scope. */
final class BillingController
{
    public function __construct(
        private readonly Billing $billing,
        private readonly PropertyScope $properties,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['lease_id' => ['nullable', 'uuid'], 'open' => ['nullable', 'boolean']]);
        $query = $this->billing->table('invoices')
            ->whereIn('property_id', $this->properties->properties($request)->select('properties.id'))
            ->orderByDesc('due_on')->orderByDesc('number');
        if (! empty($data['lease_id'])) {
            $query->where('lease_id', $data['lease_id']);
        }
        if (! empty($data['open'])) {
            $query->whereRaw('invoices.amount > coalesce((select sum(a.amount) from payment_allocations a
                    where a.invoice_id = invoices.id and not exists
                    (select 1 from payment_reversals r where r.payment_id = a.payment_id)), 0)
                + coalesce((select sum(c.amount) from credit_notes c where c.invoice_id = invoices.id), 0)');
        }
        $page = $query->paginate(25);
        $page->through(fn (object $invoice) => $this->present($invoice));

        return response()->json($page);
    }

    /** What a lease owes, has in credit and holds as deposit. */
    public function balance(Request $request, string $id): JsonResponse
    {
        $lease = $this->lease($request, $id);
        $owed = 0;
        foreach ($this->billing->table('invoices')->where('lease_id', $id)->pluck('id') as $invoice) {
            $owed += $this->billing->outstanding((string) $invoice);
        }
        $credit = 0;
        foreach ($this->billing->livePayments($id)->pluck('id') as $payment) {
            $credit += $this->billing->unused((string) $payment);
        }
        $money = fn (int $amount) => ['amount' => $amount, 'currency' => $lease->currency];

        return response()->json(['data' => [
            'outstanding' => $money($owed), 'credit' => $money($credit),
            'deposit_held' => $money($this->billing->depositHeld($id)),
        ]]);
    }

    /**
     * Issues what has fallen due between two dates on active leases: rent and charges, the
     * deposit and late fees. Running it again adds nothing already billed.
     */
    public function run(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'through' => ['required', 'date_format:Y-m-d', 'after_or_equal:from',
                'before_or_equal:'.now()->addDays(31)->toDateString()],
            'lease_id' => ['nullable', 'uuid'],
        ]);
        $user = (string) $request->user()?->getAuthIdentifier();
        $today = now()->toDateString();
        $query = Lease::query()->where('status', '<>', 'draft')
            ->whereIn('property_id', $this->properties->properties($request)->select('properties.id'))
            ->where('starts_on', '<=', $data['through'])->orderBy('id');
        if (! empty($data['lease_id'])) {
            $query->where('id', $data['lease_id']);
        }

        $created = 0;
        $skipped = [];
        foreach ($query->lockForUpdate()->get() as $lease) {
            $books = $this->billing->books($lease);
            if (! is_string($books) && ! $this->billing->hasRate($books, $lease->currency, min($data['from'], $today))) {
                $books = "Add a spot rate from {$lease->currency} to {$books->base_currency} on or before {$data['from']}.";
            }
            if (is_string($books)) {
                $skipped[] = ['lease_id' => $lease->id, 'reason' => $books];

                continue;
            }
            $created += $this->rent($books, $lease, $data['from'], $data['through'], $user)
                + $this->deposit($books, $lease, $data['from'], $data['through'], $user)
                + $this->lateFees($books, $lease, $today, $user);
            $this->billing->applyCredit($books, $lease, $today, $user);
        }
        $this->audit->record($user, 'billing.run', 'organisation', (string) $request->header('X-Organisation-Id'),
            after: $data + ['created' => $created]);

        return response()->json(['data' => ['created' => $created, 'skipped' => $skipped]]);
    }

    /** A one-off charge, with an optional tax code. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lease_id' => ['required', 'uuid'],
            'due_on' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'string', 'max:24'],
            'tax_code_id' => ['nullable', 'uuid'],
        ]);
        $lease = $this->lease($request, $data['lease_id'], lock: true);
        abort_if($lease->status === 'draft', 409, 'A draft lease cannot be billed.');
        $books = $this->booksOrFail($lease);
        $today = now()->toDateString();
        $amount = $this->amount($data['amount'], $lease->currency);
        $line = ['description' => $data['description'], 'net' => $amount];
        if (! empty($data['tax_code_id'])) {
            $line = $this->taxed($books, $line, $data['tax_code_id'], $today, $lease->currency);
        }
        $user = (string) $request->user()?->getAuthIdentifier();
        $id = $this->billing->issue($books, $lease, 'other', $today, max($data['due_on'], $today), [$line], $user);
        $this->billing->applyCredit($books, $lease, $today, $user);
        $this->audit->record($user, 'invoice.issued', 'invoice', $id, after: $data);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function credit(Request $request, string $id): JsonResponse
    {
        $invoice = $this->billing->table('invoices')->where('id', $id)->first();
        abort_if($invoice === null, 404);
        $lease = $this->lease($request, (string) $invoice->lease_id, lock: true);
        $data = $request->validate([
            'amount' => ['required', 'string', 'max:24'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $user = (string) $request->user()?->getAuthIdentifier();
        $this->billing->credit($this->booksOrFail($lease), $lease, $invoice, $this->amount($data['amount'], $lease->currency),
            $data['date'], $data['reason'], $user);
        $this->audit->record($user, 'credit_note.issued', 'invoice', $id, after: $data);

        return response()->json(null, 201);
    }

    private function rent(Books $books, Lease $lease, string $from, string $through, string $user): int
    {
        $charges = (int) $this->billing->table('lease_charges')->where('lease_id', $lease->id)->sum('amount');
        $changes = [];
        foreach ($this->billing->table('lease_amendments')->where('lease_id', $lease->id)
            ->whereNotNull('rent_amount')->orderBy('created_at')->get() as $amendment) {
            $changes[(string) $amendment->effective_on] = (int) $amendment->rent_amount;
        }
        $billed = $this->billing->table('invoices')->where('lease_id', $lease->id)->where('kind', 'rent')
            ->pluck('period_start')->all();
        $created = 0;
        foreach (Schedule::build($lease->starts_on, $through, $lease->lastDay(), $lease->frequency, $lease->rent_amount, $charges, $changes) as $row) {
            if ($row['due_on'] < $from || $row['due_on'] > $through || in_array($row['due_on'], $billed, true)) {
                continue;
            }
            $lines = [['description' => "Rent {$row['due_on']} to {$row['period_end']}", 'net' => $row['rent']]];
            if ($row['charges'] > 0) {
                $lines[] = ['description' => 'Lease charges', 'net' => $row['charges']];
            }
            $this->billing->issue($books, $lease, 'rent', min($row['due_on'], now()->toDateString()), $row['due_on'], $lines, $user,
                ['period_start' => $row['due_on'], 'period_end' => $row['period_end']]);
            $created++;
        }

        return $created;
    }

    /** Only a deposit the manager holds is billed, and a renewal keeps the one already paid. */
    private function deposit(Books $books, Lease $lease, string $from, string $through, string $user): int
    {
        if ($lease->deposit_amount === 0 || $lease->deposit_holder !== 'manager' || $lease->previous_lease_id !== null
            || $lease->starts_on < $from || $lease->starts_on > $through
            || $this->billing->table('invoices')->where('lease_id', $lease->id)->where('kind', 'deposit')->exists()) {
            return 0;
        }
        $this->billing->issue($books, $lease, 'deposit', min($lease->starts_on, now()->toDateString()), $lease->starts_on,
            [['description' => 'Security deposit', 'net' => $lease->deposit_amount]], $user);

        return 1;
    }

    /** One late fee for each rent invoice still unpaid after the grace days. */
    private function lateFees(Books $books, Lease $lease, string $today, string $user): int
    {
        if ($lease->late_fee_type === 'none') {
            return 0;
        }
        // Money already received counts before anything is called late.
        $this->billing->applyCredit($books, $lease, $today, $user);
        $latest = CarbonImmutable::parse($today)->subDays($lease->grace_days)->toDateString();
        $overdue = $this->billing->table('invoices')->where('lease_id', $lease->id)->where('kind', 'rent')
            ->where('due_on', '<', $latest)->get();
        $created = 0;
        foreach ($overdue as $invoice) {
            $owed = $this->billing->outstanding((string) $invoice->id);
            $fee = $lease->late_fee_type === 'percent'
                ? intdiv($owed * (int) $lease->late_fee_bps + 5000, 10000)
                : (int) $lease->late_fee_amount;
            if ($owed <= 0 || $fee <= 0 || $this->billing->table('invoices')->where('source_invoice_id', $invoice->id)->exists()) {
                continue;
            }
            $this->billing->issue($books, $lease, 'late_fee', $today, $today,
                [['description' => 'Late fee for '.$this->billing->label('INV', $invoice->number), 'net' => $fee]], $user,
                ['source_invoice_id' => $invoice->id]);
            $created++;
        }

        return $created;
    }

    /**
     * @param  array{description: string, net: int}  $line
     * @return array{description: string, net: int, tax: int, tax_code: string, tax_rate_bps: int}
     */
    private function taxed(Books $books, array $line, string $codeId, string $date, string $currency): array
    {
        $code = $this->billing->table('tax_codes')->where('books_id', $books->id)->where('id', $codeId)->first();
        abort_if($code === null, 404);
        $rate = $this->billing->table('tax_rates')->where('tax_code_id', $codeId)->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')->value('rate_bps');
        if ($rate === null || in_array($code->kind, ['withholding', 'reverse_charge'], true)) {
            throw ValidationException::withMessages(['tax_code_id' => $rate === null
                ? 'This tax code has no rate yet.' : 'This kind of tax is not supported on invoices yet.']);
        }
        $result = TaxCalculator::calculate(Money::ofMinor($line['net'], $currency), [[
            'code' => (string) $code->code, 'kind' => (string) $code->kind, 'rate_bps' => (int) $rate,
            'inclusive' => (bool) $code->inclusive, 'compound' => false,
        ]]);

        return ['description' => $line['description'], 'net' => $result['net']->amount,
            'tax' => $result['gross']->amount - $result['net']->amount, 'tax_code' => (string) $code->code,
            'tax_rate_bps' => (int) $rate];
    }

    private function lease(Request $request, string $id, bool $lock = false): Lease
    {
        $query = Lease::query()->whereIn('property_id', $this->properties->properties($request)->select('properties.id'));

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    private function booksOrFail(Lease $lease): Books
    {
        $books = $this->billing->books($lease);
        abort_if(is_string($books), 409, is_string($books) ? $books : '');

        return $books;
    }

    private function amount(string $input, string $currency): int
    {
        try {
            $amount = Money::parse($input, $currency)->amount;
        } catch (InvalidArgumentException|OverflowException) {
            $amount = 0;
        }
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => "Enter an amount in {$currency} above zero."]);
        }

        return $amount;
    }

    /** @return array<string, mixed> */
    private function present(object $invoice): array
    {
        /** @var \stdClass $invoice */
        $money = fn (int $amount) => ['amount' => $amount, 'currency' => $invoice->currency];
        $outstanding = $this->billing->outstanding($invoice->id);

        return [
            'id' => $invoice->id, 'number' => $this->billing->label('INV', $invoice->number), 'kind' => $invoice->kind,
            'lease_id' => $invoice->lease_id, 'issued_on' => $invoice->issued_on, 'due_on' => $invoice->due_on,
            'amount' => $money((int) $invoice->amount), 'outstanding' => $money($outstanding),
            'status' => $outstanding === 0 ? 'settled' : ($invoice->due_on < now()->toDateString() ? 'overdue' : 'open'),
            'lines' => $this->billing->table('invoice_lines')->where('invoice_id', $invoice->id)->orderBy('id')->get()
                ->map(fn (\stdClass $line) => [
                    'description' => $line->description, 'net' => $money((int) $line->net), 'tax' => $money((int) $line->tax),
                ])->all(),
        ];
    }
}
