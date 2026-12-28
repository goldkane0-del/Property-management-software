<?php

namespace App\Support\Billing;

use App\Models\Books;
use App\Models\Lease;
use App\Models\Property;
use App\Support\Accounting\Conversion;
use App\Support\Accounting\Ledger;
use App\Support\Database\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invoices, payments and what joins them. Every change to money posts to the ledger in the same
 * transaction. Callers lock the lease first, so two requests cannot spend the same money.
 */
final class Billing
{
    public function __construct(private readonly TenantContext $context, private readonly Ledger $ledger) {}

    public function table(string $name): Builder
    {
        return DB::table($name)->where("{$name}.organisation_id", $this->context->organisationId());
    }

    /** The books a lease is billed into, or a reason it cannot be. */
    public function books(Lease $lease): Books|string
    {
        $entity = Property::query()->findOrFail($lease->property_id)->getAttribute('legal_entity_id');
        $books = Books::query()->where('legal_entity_id', $entity)->first();
        if ($books === null) {
            return 'Set up the books for this legal entity first.';
        }

        return $books;
    }

    public function hasRate(Books $books, string $currency, string $date): bool
    {
        return $currency === $books->base_currency || $this->table('exchange_rates')->where('from_currency', $currency)
            ->where('to_currency', $books->base_currency)->where('type', 'spot')->where('rate_date', '<=', $date)->exists();
    }

    /** Held for an owner if one is recorded; a head lease or no owner means the company's own income. */
    public function managed(Lease $lease, string $date): bool
    {
        $current = fn (string $table) => $this->table($table)->where('property_id', $lease->property_id)
            ->where('starts_on', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->exists();

        return ! $current('head_leases') && ($current('ownerships') || $current('management_agreements'));
    }

    /**
     * @param  list<array{description: string, net: int, tax?: int, tax_code?: ?string, tax_rate_bps?: ?int}>  $lines
     * @param  array{period_start?: ?string, period_end?: ?string, source_invoice_id?: ?string}  $more
     */
    public function issue(Books $books, Lease $lease, string $kind, string $issuedOn, string $dueOn, array $lines, string $userId, array $more = []): string
    {
        $net = array_sum(array_column($lines, 'net'));
        $tax = array_sum(array_map(fn (array $line) => $line['tax'] ?? 0, $lines));
        $managed = $this->managed($lease, $issuedOn);
        $party = $this->table('lease_tenants')->join('tenants', 'tenants.id', '=', 'lease_tenants.tenant_id')
            ->where('lease_tenants.lease_id', $lease->id)->where('lease_tenants.is_primary', true)->value('tenants.party_id');
        $rate = $this->ledger->rate($books, $lease->currency, $issuedOn);
        $base = $this->toBase($books, $lease, $net + $tax, $rate);
        $id = $this->insert('invoices', [
            'rate' => $rate, 'base_amount' => $base,
            'books_id' => $books->id, 'lease_id' => $lease->id, 'property_id' => $lease->property_id,
            'unit_id' => $lease->unit_id, 'party_id' => $party, 'number' => $this->next($books, 'next_invoice'),
            'kind' => $kind, 'managed' => $managed, 'issued_on' => $issuedOn, 'due_on' => $dueOn,
            'currency' => $lease->currency, 'amount' => $net + $tax, 'created_by' => $userId,
        ] + $more);
        foreach ($lines as $line) {
            $this->insert('invoice_lines', ['invoice_id' => $id] + $line);
        }
        $about = $this->about($lease, $party);
        $this->ledger->post($books, $issuedOn, $this->label('INV', $this->table('invoices')->where('id', $id)->value('number')),
            $this->invoiceLines($books, $lease, $managed, $kind === 'deposit', $net + $tax, $tax, $base, $rate, $issuedOn, $about),
            ['type' => 'invoice', 'id' => $id, 'event' => 'issued'], $userId);

        return $id;
    }

    /** Takes back part or all of what is still owed on an invoice. */
    public function credit(Books $books, Lease $lease, object $invoice, int $amount, string $date, string $reason, string $userId): void
    {
        /** @var \stdClass $invoice */
        if ($amount > $this->outstanding($invoice->id)) {
            throw ValidationException::withMessages(['amount' => 'This is more than is still owed on the invoice.']);
        }
        if ($date < $invoice->issued_on) {
            throw ValidationException::withMessages(['date' => "A credit note cannot be dated before {$invoice->issued_on}."]);
        }
        $base = $amount === $this->outstanding($invoice->id)
            ? $this->baseOwed($invoice->id)
            : $this->toBase($books, $lease, $amount, $this->numeric($invoice->rate));
        $number = $this->next($books, 'next_credit');
        $id = $this->insert('credit_notes', ['books_id' => $books->id, 'lease_id' => $lease->id, 'invoice_id' => $invoice->id,
            'number' => $number, 'issued_on' => $date, 'currency' => $invoice->currency, 'amount' => $amount,
            'reason' => $reason, 'created_by' => $userId, 'base_amount' => $base]);
        // The same accounts as the invoice, the other way round, with tax in proportion.
        $totalTax = (int) $this->table('invoice_lines')->where('invoice_id', $invoice->id)->sum('tax');
        $tax = intdiv(2 * $amount * $totalTax + (int) $invoice->amount, 2 * (int) $invoice->amount);
        $lines = array_map(fn (array $line) => ['amount' => -$line['amount'], 'base_amount' => -$line['base_amount']] + $line, $this->invoiceLines(
            $books, $lease, (bool) $invoice->managed, $invoice->kind === 'deposit', $amount, $tax, $base,
            $this->numeric($invoice->rate), $date, $this->about($lease, $invoice->party_id)));
        $this->ledger->post($books, $date, $this->label('CN', $number), $lines,
            ['type' => 'credit_note', 'id' => $id, 'event' => 'issued'], $userId);
    }

    /** Puts money received and not yet used against the oldest open invoices. */
    public function applyCredit(Books $books, Lease $lease, string $date, string $userId): void
    {
        $invoices = $this->table('invoices')->where('lease_id', $lease->id)
            ->orderBy('due_on')->orderBy('number')->get();
        $payments = $this->livePayments($lease->id)->orderBy('received_on')->orderBy('number')->get();
        foreach ($payments as $payment) {
            $left = $this->unused($payment->id);
            foreach ($invoices as $invoice) {
                // Money held for an owner stays apart from the company's own.
                if ($left <= 0 || (bool) $invoice->managed !== (bool) $payment->managed) {
                    continue;
                }
                $take = min($left, $this->outstanding($invoice->id));
                if ($take <= 0) {
                    continue;
                }
                $this->allocate($books, $lease, $payment, $invoice, $take, max($date, $payment->received_on, $invoice->issued_on), $userId);
                $left -= $take;
            }
        }
    }

    public function outstanding(string $invoiceId): int
    {
        $amount = (int) $this->table('invoices')->where('id', $invoiceId)->value('amount');
        $paid = (int) $this->table('payment_allocations')->where('invoice_id', $invoiceId)
            ->whereNotIn('payment_id', $this->table('payment_reversals')->select('payment_id'))->sum('amount');

        return $amount - $paid - (int) $this->table('credit_notes')->where('invoice_id', $invoiceId)->sum('amount');
    }

    /** What is left of a payment: not allocated, not refunded, not reversed. */
    public function unused(string $paymentId): int
    {
        if ($this->table('payment_reversals')->where('payment_id', $paymentId)->exists()) {
            return 0;
        }

        return (int) $this->table('payments')->where('id', $paymentId)->value('amount')
            - (int) $this->table('payment_allocations')->where('payment_id', $paymentId)->sum('amount')
            - (int) $this->table('refunds')->where('payment_id', $paymentId)->sum('amount');
    }

    /** Deposit money received for a lease and not yet returned. */
    public function depositHeld(string $leaseId): int
    {
        $received = (int) $this->table('payment_allocations')
            ->join('invoices', 'invoices.id', '=', 'payment_allocations.invoice_id')
            ->where('payment_allocations.lease_id', $leaseId)->where('invoices.kind', 'deposit')
            ->whereNotIn('payment_allocations.payment_id', $this->table('payment_reversals')->select('payment_id'))
            ->sum('payment_allocations.amount');

        return $received - (int) $this->table('deposit_returns')->where('lease_id', $leaseId)->sum('amount');
    }

    public function livePayments(string $leaseId): Builder
    {
        return $this->table('payments')->where('lease_id', $leaseId)
            ->whereNotIn('id', $this->table('payment_reversals')->select('payment_id'));
    }

    /** @return array{property_id: string, unit_id: string, lease_id: string, party_id: ?string} */
    public function about(Lease $lease, mixed $party = null): array
    {
        return ['property_id' => $lease->property_id, 'unit_id' => $lease->unit_id, 'lease_id' => $lease->id,
            'party_id' => is_string($party) ? $party : null];
    }

    /** Value in base still owed on an invoice. */
    public function baseOwed(string $invoiceId): int
    {
        $base = (int) $this->table('invoices')->where('id', $invoiceId)->value('base_amount');
        $paid = (int) $this->table('payment_allocations')->where('invoice_id', $invoiceId)
            ->whereNotIn('payment_id', $this->table('payment_reversals')->select('payment_id'))->sum('invoice_base');

        return $base - $paid - (int) $this->table('credit_notes')->where('invoice_id', $invoiceId)->sum('base_amount');
    }

    /** Value in base of an unused part of a payment. Using all of it takes exactly what is left. */
    public function paymentBase(Books $books, Lease $lease, object $payment, int $amount): int
    {
        /** @var \stdClass $payment */
        if ($amount !== $this->unused($payment->id)) {
            return $this->toBase($books, $lease, $amount, $this->numeric($payment->rate));
        }

        return (int) $payment->base_amount
            - (int) $this->table('payment_allocations')->where('payment_id', $payment->id)->sum('payment_base')
            - (int) $this->table('refunds')->where('payment_id', $payment->id)->sum('base_amount');
    }

    /** Value in base of the deposit held, at the rates it arrived at. */
    public function depositBase(string $leaseId): int
    {
        $received = (int) $this->table('payment_allocations')
            ->join('invoices', 'invoices.id', '=', 'payment_allocations.invoice_id')
            ->where('payment_allocations.lease_id', $leaseId)->where('invoices.kind', 'deposit')
            ->whereNotIn('payment_allocations.payment_id', $this->table('payment_reversals')->select('payment_id'))
            ->sum('payment_allocations.payment_base');

        return $received - (int) $this->table('deposit_returns')->where('lease_id', $leaseId)->sum('base_amount');
    }

    /**
     * Records money received as the tenant's credit, then applies it to what they owe.
     *
     * @param  array{received_on: string, method: string, reference: ?string, amount: int, request_key: string, request_hash: string}  $data
     */
    public function receive(Books $books, Lease $lease, array $data, string $userId): string
    {
        $managed = $this->managed($lease, $data['received_on']);
        $rate = $this->ledger->rate($books, $lease->currency, $data['received_on']);
        $base = $this->toBase($books, $lease, $data['amount'], $rate);
        $number = $this->next($books, 'next_receipt');
        $id = $this->insert('payments', $data + ['books_id' => $books->id, 'lease_id' => $lease->id, 'number' => $number,
            'managed' => $managed, 'currency' => $lease->currency, 'rate' => $rate, 'base_amount' => $base,
            'created_by' => $userId]);
        $online = in_array($data['method'], ['stripe', 'paystack'], true);
        $this->event($books, $lease, $managed, $online ? 'gateway_received' : 'payment_received', $data['amount'], $base,
            $rate, $data['received_on'], $this->label('RCT', $number), 'payment', $id, $userId);
        $this->applyCredit($books, $lease, $data['received_on'], $userId);

        return $id;
    }

    /** Posts one of the two-sided accounting events, at a value already decided. */
    public function event(Books $books, Lease $lease, bool $managed, string $event, int $amount, int $base, string $rate, string $date, string $label, string $type, string $id, string $userId): void
    {
        $event = ($managed ? 'managed.' : 'owned.').$event;
        [$debit, $credit] = $this->ledger->rule($books, $event, $date);
        $line = ['currency' => $lease->currency, 'rate' => $this->numeric($rate)] + $this->about($lease);
        $this->ledger->post($books, $date, $label, [
            ['account_id' => $this->ledger->account($books, $debit, $date), 'amount' => $amount, 'base_amount' => $base] + $line,
            ['account_id' => $this->ledger->account($books, $credit, $date), 'amount' => -$amount, 'base_amount' => -$base] + $line,
        ], ['type' => $type, 'id' => $id, 'event' => $event], $userId);
    }

    public function next(Books $books, string $counter): int
    {
        // Holds the books until commit, so numbers have no gaps.
        $row = DB::selectOne("update books set {$counter} = {$counter} + 1 where id = ? returning {$counter} - 1 as number", [$books->id]);

        return (int) $row->number;
    }

    public function label(string $prefix, mixed $number): string
    {
        return sprintf('%s-%06d', $prefix, (int) $number);
    }

    /** @param array<string, mixed> $values */
    public function insert(string $table, array $values): string
    {
        $id = (string) Str::uuid7();
        DB::table($table)->insert($values + ['id' => $id, 'organisation_id' => $this->context->organisationId(),
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** @return numeric-string */
    public function numeric(mixed $value): string
    {
        return is_numeric($value) ? (string) $value : throw new \UnexpectedValueException('Not a rate.');
    }

    public function toBase(Books $books, Lease $lease, int $amount, string $rate): int
    {
        return Conversion::toBase($amount, $lease->currency, $books->base_currency, $this->numeric($rate), $books->rounding);
    }

    /**
     * Settles part of an invoice with part of a payment. The invoice leaves at the rate it was
     * raised and the money at the rate it arrived; the difference is an exchange gain or loss.
     */
    private function allocate(Books $books, Lease $lease, object $payment, object $invoice, int $amount, string $date, string $userId): void
    {
        /** @var \stdClass $payment */
        /** @var \stdClass $invoice */
        $invoiceBase = $amount === $this->outstanding($invoice->id)
            ? $this->baseOwed($invoice->id)
            : $this->toBase($books, $lease, $amount, $this->numeric($invoice->rate));
        $paymentBase = $this->paymentBase($books, $lease, $payment, $amount);
        $id = $this->insert('payment_allocations', ['lease_id' => $lease->id, 'payment_id' => $payment->id,
            'invoice_id' => $invoice->id, 'amount' => $amount, 'allocated_on' => $date,
            'invoice_base' => $invoiceBase, 'payment_base' => $paymentBase]);
        $managed = (bool) $invoice->managed;
        $deposit = $invoice->kind === 'deposit';
        $label = $this->label('RCT', $payment->number).' → '.$this->label('INV', $invoice->number);
        // Where a second entry follows, its difference cancels this one through the clearing account.
        $passes = $managed || $deposit;
        $from = ['rate' => $this->numeric($payment->rate), 'base' => $paymentBase];
        $to = ['rate' => $this->numeric($invoice->rate), 'base' => $invoiceBase];
        $this->settle($books, $lease, $managed, 'credit_applied', $amount, $from, $to, $passes, $date, $label, $id, $userId);
        // Collected rent becomes the owner's money; a collected deposit becomes money held.
        if ($passes) {
            $this->settle($books, $lease, $managed, $deposit ? 'deposit_held' : 'rent_released', $amount, $to, $from, true, $date, $label, $id, $userId);
        }
    }

    /**
     * @param  array{rate: numeric-string, base: int}  $debit
     * @param  array{rate: numeric-string, base: int}  $credit
     */
    private function settle(Books $books, Lease $lease, bool $managed, string $event, int $amount, array $debit, array $credit, bool $clearing, string $date, string $label, string $id, string $userId): void
    {
        $event = ($managed ? 'managed.' : 'owned.').$event;
        [$debitRole, $creditRole] = $this->ledger->rule($books, $event, $date);
        $about = ['currency' => $lease->currency] + $this->about($lease);
        $lines = [
            ['account_id' => $this->ledger->account($books, $debitRole, $date), 'amount' => $amount,
                'base_amount' => $debit['base'], 'rate' => $debit['rate']] + $about,
            ['account_id' => $this->ledger->account($books, $creditRole, $date), 'amount' => -$amount,
                'base_amount' => -$credit['base'], 'rate' => $credit['rate']] + $about,
        ];
        $difference = $credit['base'] - $debit['base'];
        if ($difference !== 0) {
            $role = $clearing ? 'fx_clearing' : ($difference > 0 ? 'fx_loss' : 'fx_gain');
            $lines[] = ['account_id' => $this->ledger->account($books, $role, $date), 'amount' => 0,
                'base_amount' => $difference, 'rate' => $debit['rate']] + $about;
        }
        $this->ledger->post($books, $date, $label, $lines, ['type' => 'allocation', 'id' => $id, 'event' => $event], $userId);
    }

    /**
     * What an invoice posts: owed by the tenant, against the owner, the deposit or the company's
     * income. Tax on the company's own income is owed to the tax authority.
     *
     * @param  array{property_id: string, unit_id: string, lease_id: string, party_id: ?string}  $about
     * @return list<array{account_id: string, amount: int, base_amount: int, rate: numeric-string, currency: string, property_id: string, unit_id: string, lease_id: string, party_id: ?string}>
     */
    private function invoiceLines(Books $books, Lease $lease, bool $managed, bool $deposit, int $total, int $tax, int $base, string $rate, string $date, array $about): array
    {
        [$debit, $credit] = $this->ledger->rule($books, ($managed ? 'managed.' : 'owned.').($deposit ? 'deposit' : 'rent').'_invoiced', $date);
        $split = ! $managed && ! $deposit && $tax > 0;
        $taxBase = $split ? $this->toBase($books, $lease, $tax, $rate) : 0;
        $line = fn (string $role, int $amount, int $value) => ['account_id' => $this->ledger->account($books, $role, $date),
            'amount' => $amount, 'base_amount' => $value, 'rate' => $this->numeric($rate), 'currency' => $lease->currency] + $about;
        $lines = [$line($debit, $total, $base), $line($credit, -($total - ($split ? $tax : 0)), -($base - $taxBase))];
        if ($split) {
            $lines[] = $line('tax_payable', -$tax, -$taxBase);
        }

        return array_values(array_filter($lines, fn (array $line) => $line['amount'] !== 0));
    }
}
