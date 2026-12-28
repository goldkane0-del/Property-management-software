<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Books;
use App\Models\Lease;
use App\Support\Access\PropertyScope;
use App\Support\Accounting\Ledger;
use App\Support\Audit\Audit;
use App\Support\Billing\Billing;
use App\Support\Money\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/**
 * Money received and given back, recorded by staff. Each receipt has a number. A repeated
 * request with the same Idempotency-Key records nothing new.
 */
final class PaymentController
{
    public function __construct(
        private readonly Billing $billing,
        private readonly Ledger $ledger,
        private readonly PropertyScope $properties,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['lease_id' => ['nullable', 'uuid']]);
        $query = $this->billing->table('payments')
            ->whereIn('lease_id', Lease::query()->select('id')
                ->whereIn('property_id', $this->properties->properties($request)->select('properties.id')))
            ->orderByDesc('received_on')->orderByDesc('number');
        if (! empty($data['lease_id'])) {
            $query->where('lease_id', $data['lease_id']);
        }
        $page = $query->paginate(25);
        $page->through(fn (object $payment) => $this->present($payment));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lease_id' => ['required', 'uuid'],
            'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'string', 'max:24'],
            'method' => ['required', Rule::in(['cash', 'bank_transfer', 'cheque'])],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        $lease = $this->lease($request, $data['lease_id']);
        [$key, $hash, $earlier] = $this->repeat($request, 'payments', $data);
        if ($earlier !== null) {
            return response()->json(['data' => $this->present($earlier)]);
        }
        abort_if($lease->status === 'draft', 409, 'A draft lease cannot take payments.');
        $books = $this->books($lease);
        $amount = $this->amount($data['amount'], $lease->currency);
        $user = $this->user($request);
        $id = $this->billing->receive($books, $lease, [
            'received_on' => $data['received_on'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
            'amount' => $amount, 'request_key' => $key, 'request_hash' => $hash,
        ], $user);
        $this->audit->record($user, 'payment.recorded', 'payment', $id, after: $data);

        return response()->json(['data' => $this->present($this->payment($id))], 201);
    }

    /** For a bounced or wrongly entered payment: everything it paid becomes owed again. */
    public function reverse(Request $request, string $id): JsonResponse
    {
        $payment = $this->payment($id);
        $lease = $this->lease($request, $payment->lease_id);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        abort_if($this->billing->table('payment_reversals')->where('payment_id', $id)->exists(), 409, 'This payment is already reversed.');
        abort_if($this->billing->table('refunds')->where('payment_id', $id)->exists(), 409, 'A refunded payment cannot be reversed.');
        $allocations = $this->billing->table('payment_allocations')->where('payment_id', $id)->get();
        // Deposit money already given back cannot then turn out never to have arrived.
        $deposit = (int) $this->billing->table('payment_allocations')
            ->join('invoices', 'invoices.id', '=', 'payment_allocations.invoice_id')
            ->where('payment_allocations.payment_id', $id)->where('invoices.kind', 'deposit')->sum('payment_allocations.amount');
        abort_if($deposit > $this->billing->depositHeld($lease->id), 409, 'The deposit from this payment has been returned.');

        $books = $this->books($lease);
        $user = $this->user($request);
        $entries = $this->billing->table('journal_entries')
            ->where(fn ($q) => $q->where(fn ($p) => $p->where('source_type', 'payment')->where('source_id', $id))
                ->orWhere(fn ($a) => $a->where('source_type', 'allocation')->whereIn('source_id', $allocations->pluck('id'))))
            ->orderBy('number')->get();
        foreach ($entries as $entry) {
            $this->ledger->reverse($books, (string) $entry->id, max($data['date'], (string) $entry->entry_date), $data['reason'], $user);
        }
        $this->billing->insert('payment_reversals', ['lease_id' => $lease->id, 'payment_id' => $id,
            'reversed_on' => $data['date'], 'reason' => $data['reason'], 'created_by' => $user]);
        $this->audit->record($user, 'payment.reversed', 'payment', $id, after: $data);

        return response()->json(null, 201);
    }

    /** Returns money not applied to any invoice. */
    public function refund(Request $request, string $id): JsonResponse
    {
        $payment = $this->payment($id);
        $lease = $this->lease($request, $payment->lease_id);
        $data = $request->validate($this->returnRules());
        [$key, $hash, $earlier] = $this->repeat($request, 'refunds', $data + ['payment_id' => $id]);
        if ($earlier !== null) {
            return response()->json(null, 200);
        }
        $amount = $this->amount($data['amount'], $lease->currency);
        if ($amount > $this->billing->unused($id)) {
            throw ValidationException::withMessages(['amount' => 'This is more than the unused part of the payment.']);
        }
        if ($data['date'] < $payment->received_on) {
            throw ValidationException::withMessages(['date' => "A refund cannot be dated before {$payment->received_on}."]);
        }
        abort_if(in_array($payment->method, ['stripe', 'paystack'], true), 409,
            'Online payments cannot be refunded here yet. Refund with the provider, then reverse the payment.');
        $books = $this->books($lease);
        $user = $this->user($request);
        $base = $this->billing->paymentBase($books, $lease, $payment, $amount);
        $refund = $this->billing->insert('refunds', ['books_id' => $books->id, 'lease_id' => $lease->id, 'payment_id' => $id,
            'base_amount' => $base,
            'refunded_on' => $data['date'], 'currency' => $lease->currency, 'amount' => $amount, 'reason' => $data['reason'],
            'request_key' => $key, 'request_hash' => $hash, 'created_by' => $user]);
        $this->billing->event($books, $lease, (bool) $payment->managed, 'refund', $amount, $base,
            $this->billing->numeric($payment->rate), $data['date'],
            'Refund of '.$this->billing->label('RCT', $payment->number), 'refund', $refund, $user);
        $this->audit->record($user, 'payment.refunded', 'payment', $id, after: $data);

        return response()->json(null, 201);
    }

    public function returnDeposit(Request $request, string $id): JsonResponse
    {
        $lease = $this->lease($request, $id);
        $data = $request->validate($this->returnRules());
        [$key, $hash, $earlier] = $this->repeat($request, 'deposit_returns', $data + ['lease_id' => $id]);
        if ($earlier !== null) {
            return response()->json(null, 200);
        }
        $amount = $this->amount($data['amount'], $lease->currency);
        if ($amount > $this->billing->depositHeld($id)) {
            throw ValidationException::withMessages(['amount' => 'This is more than the deposit held.']);
        }
        $books = $this->books($lease);
        $user = $this->user($request);
        $invoice = $this->billing->table('invoices')->where('lease_id', $id)->where('kind', 'deposit')->first();
        abort_if($invoice === null, 409, 'No deposit was billed on this lease.');
        // It leaves at the value it is carried at, so returning it makes no gain or loss.
        $held = $this->billing->depositHeld($id);
        $base = $amount === $held ? $this->billing->depositBase($id)
            : intdiv(2 * $this->billing->depositBase($id) * $amount + $held, 2 * $held);
        $return = $this->billing->insert('deposit_returns', ['books_id' => $books->id, 'lease_id' => $id,
            'base_amount' => $base,
            'returned_on' => $data['date'], 'currency' => $lease->currency, 'amount' => $amount, 'reason' => $data['reason'],
            'request_key' => $key, 'request_hash' => $hash, 'created_by' => $user]);
        $this->billing->event($books, $lease, (bool) $invoice->managed, 'deposit_returned', $amount, $base,
            $this->billing->numeric($invoice->rate), $data['date'],
            'Deposit returned', 'deposit_return', $return, $user);
        $this->audit->record($user, 'deposit.returned', 'lease', $id, after: $data);

        return response()->json(null, 201);
    }

    /** @return array<string, list<string>> */
    private function returnRules(): array
    {
        return [
            'amount' => ['required', 'string', 'max:24'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{string, string, ?object} The key, the request's fingerprint and what it already made.
     */
    private function repeat(Request $request, string $table, array $data): array
    {
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'An Idempotency-Key header holding a UUID is required.');
        $hash = hash('sha256', (string) json_encode($data));
        $earlier = $this->billing->table($table)->where('request_key', $key)->first();
        abort_if($earlier !== null && $earlier->request_hash !== $hash, 409, 'This key was already used for a different request.');

        return [$key, $hash, $earlier];
    }

    /** Locks the lease: every money change on it then happens one at a time. */
    private function lease(Request $request, string $id): Lease
    {
        return Lease::query()->whereIn('property_id', $this->properties->properties($request)->select('properties.id'))
            ->lockForUpdate()->findOrFail($id);
    }

    private function books(Lease $lease): Books
    {
        $books = $this->billing->books($lease);
        abort_if(is_string($books), 409, is_string($books) ? $books : '');

        return $books;
    }

    /** @return \stdClass */
    private function payment(string $id): object
    {
        $payment = $this->billing->table('payments')->where('id', $id)->first();
        abort_if($payment === null, 404);

        /** @var \stdClass $payment */
        return $payment;
    }

    private function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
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
    private function present(object $payment): array
    {
        /** @var \stdClass $payment */
        $money = fn (int $amount) => ['amount' => $amount, 'currency' => $payment->currency];

        return [
            'id' => $payment->id, 'number' => $this->billing->label('RCT', $payment->number), 'lease_id' => $payment->lease_id,
            'received_on' => $payment->received_on, 'method' => $payment->method, 'reference' => $payment->reference,
            'amount' => $money((int) $payment->amount), 'unused' => $money($this->billing->unused($payment->id)),
            'reversed' => $this->billing->table('payment_reversals')->where('payment_id', $payment->id)->exists(),
            'allocations' => $this->billing->table('payment_allocations')
                ->join('invoices', 'invoices.id', '=', 'payment_allocations.invoice_id')
                ->where('payment_allocations.payment_id', $payment->id)->orderBy('invoices.number')
                ->get(['invoices.number', 'payment_allocations.amount'])
                ->map(fn (\stdClass $a) => ['invoice' => $this->billing->label('INV', $a->number), 'amount' => $money((int) $a->amount)])
                ->all(),
        ];
    }
}
