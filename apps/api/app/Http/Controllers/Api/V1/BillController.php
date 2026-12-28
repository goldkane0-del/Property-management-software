<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\HandlesMoney;
use App\Models\Books;
use App\Models\Property;
use App\Support\Accounting\Conversion;
use App\Support\Accounting\Ledger;
use App\Support\Audit\Audit;
use App\Support\Banking\Funds;
use App\Support\Billing\Billing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * What the company owes. A bill for a managed property is charged to the owner's money and paid
 * from trust; the company's own bill goes to an expense account and is paid from its bank.
 */
final class BillController
{
    use HandlesMoney;

    public function __construct(
        private readonly Funds $funds,
        private readonly Ledger $ledger,
        private readonly Billing $billing,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['books_id' => ['required', 'uuid']]);
        $page = $this->funds->table('bills')->where('books_id', $data['books_id'])->orderByDesc('due_on')->orderByDesc('id')->paginate(25);
        $page->through(fn (object $bill) => $this->present($bill));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'],
            'property_id' => ['nullable', 'uuid'],
            'account_id' => ['nullable', 'uuid'],
            'payee' => ['required', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:200'],
            'amount' => ['required', 'string', 'max:24'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
        ]);
        $books = $this->books($data['books_id']);
        [$key, $hash, $earlier] = $this->repeat($request, 'bills', $data);
        if ($earlier !== null) {
            return response()->json(['data' => $this->present($earlier)]);
        }
        $property = empty($data['property_id']) ? null : Property::query()
            ->where('legal_entity_id', $books->legal_entity_id)->findOrFail($data['property_id']);
        $managed = $property !== null && $this->managed($property->id, $data['issued_on']);
        $currency = $property === null ? $books->base_currency : (string) $property->getAttribute('currency');
        $amount = $this->amount('amount', $data['amount'], $currency);
        $rate = $this->ledger->rate($books, $currency, $data['issued_on']);
        $base = Conversion::toBase($amount, $currency, $books->base_currency, $rate, $books->rounding);

        if ($managed) {
            [$debit, $credit] = $this->ledger->rule($books, 'managed.repair_billed', $data['issued_on']);
            $debit = $this->ledger->account($books, $debit, $data['issued_on']);
            $account = null;
        } else {
            $account = $this->funds->table('accounts')->where('books_id', $books->id)->where('type', 'expense')
                ->whereNull('archived_at')->where('id', (string) ($data['account_id'] ?? ''))->value('id');
            if ($account === null) {
                throw ValidationException::withMessages(['account_id' => 'Choose an expense account.']);
            }
            $debit = (string) $account;
            $credit = 'accounts_payable';
        }
        $id = $this->funds->insert('bills', [
            'books_id' => $books->id, 'property_id' => $property?->id, 'account_id' => $account, 'managed' => $managed,
            'payee' => $data['payee'], 'reference' => $data['reference'] ?? null, 'description' => $data['description'],
            'dated_on' => $data['issued_on'], 'due_on' => $data['due_on'], 'currency' => $currency, 'amount' => $amount,
            'base_amount' => $base, 'rate' => $rate, 'request_key' => $key, 'request_hash' => $hash,
            'created_by' => $this->user($request),
        ]);
        $line = ['currency' => $currency, 'rate' => $rate, 'property_id' => $property?->id];
        $this->ledger->post($books, $data['issued_on'], mb_substr("Bill from {$data['payee']}: {$data['description']}", 0, 240), [
            ['account_id' => $debit, 'amount' => $amount, 'base_amount' => $base] + $line,
            ['account_id' => $this->ledger->account($books, $credit, $data['issued_on']), 'amount' => -$amount, 'base_amount' => -$base] + $line,
        ], ['type' => 'bill', 'id' => $id, 'event' => $managed ? 'managed.repair_billed' : 'owned.bill'], $this->user($request));
        $this->audit->record($this->user($request), 'bill.recorded', 'bill', $id, after: $data);

        return response()->json(['data' => $this->present($this->bill($id))], 201);
    }

    public function pay(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'string', 'max:24'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $books = $this->books((string) $this->bill($id)->books_id);
        $bill = $this->bill($id);
        [$key, $hash, $earlier] = $this->repeat($request, 'bill_payments', $data + ['bill_id' => $id]);
        if ($earlier !== null) {
            return response()->json(['data' => $this->present($bill)]);
        }
        abort_if($bill->voided_at !== null, 409, 'This bill was voided.');
        $amount = $this->amount('amount', $data['amount'], $bill->currency);
        $owed = $this->owed($bill);
        if ($amount > $owed) {
            throw ValidationException::withMessages(['amount' => 'This is more than is still owed on the bill.']);
        }
        if ($data['date'] < $bill->dated_on) {
            throw ValidationException::withMessages(['date' => "A bill cannot be paid before {$bill->dated_on}."]);
        }
        $managed = (bool) $bill->managed;
        if ($managed && ! $books->getAttribute('allow_negative_owner_funds')) {
            // Paying would otherwise use another owner's or a tenant's money.
            abort_if($this->funds->balance($books, 'owner_funds', $bill->currency, property: $bill->property_id) > 0, 409,
                'The owner of this property does not have enough money in trust to cover this bill.');
        }
        // What the bill was recorded at.
        $billed = $amount === $owed
            ? (int) $bill->base_amount - (int) $this->funds->table('bill_payments')->where('bill_id', $id)->sum('base_amount')
            : Conversion::toBase($amount, $bill->currency, $books->base_currency, $this->billing->numeric($bill->rate), $books->rounding);
        // Client money is held in the bill's own currency, so only the company gains or loses by the rate.
        $rate = $managed ? $this->billing->numeric($bill->rate) : $this->ledger->rate($books, $bill->currency, $data['date']);
        $paid = $managed ? $billed : Conversion::toBase($amount, $bill->currency, $books->base_currency, $rate, $books->rounding);

        $payment = $this->funds->insert('bill_payments', ['books_id' => $books->id, 'bill_id' => $id, 'dated_on' => $data['date'],
            'currency' => $bill->currency, 'amount' => $amount, 'base_amount' => $billed, 'request_key' => $key,
            'request_hash' => $hash, 'created_by' => $this->user($request)]);
        $event = $managed ? 'managed.vendor_paid' : 'owned.vendor_paid';
        [$debit, $credit] = $this->ledger->rule($books, $event, $data['date']);
        $line = ['currency' => $bill->currency, 'rate' => $rate, 'property_id' => $bill->property_id];
        $lines = [
            ['account_id' => $this->ledger->account($books, $debit, $data['date']), 'amount' => $amount, 'base_amount' => $billed] + $line,
            ['account_id' => $this->ledger->account($books, $credit, $data['date']), 'amount' => -$amount, 'base_amount' => -$paid] + $line,
        ];
        if ($paid !== $billed) {
            $lines[] = ['account_id' => $this->ledger->account($books, $paid > $billed ? 'fx_loss' : 'fx_gain', $data['date']),
                'amount' => 0, 'base_amount' => $paid - $billed] + $line;
        }
        $this->ledger->post($books, $data['date'], mb_substr("Paid {$bill->payee}", 0, 240), $lines,
            ['type' => 'bill_payment', 'id' => $payment, 'event' => $event], $this->user($request));
        $this->audit->record($this->user($request), 'bill.paid', 'bill', $id, after: $data);

        return response()->json(['data' => $this->present($this->bill($id))], 201);
    }

    /** For a bill entered by mistake, while nothing has been paid. */
    public function void(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $books = $this->books((string) $this->bill($id)->books_id);
        $bill = $this->bill($id);
        abort_if($bill->voided_at !== null, 409, 'This bill was already voided.');
        abort_if($this->funds->table('bill_payments')->where('bill_id', $id)->exists(), 409, 'A paid bill cannot be voided.');
        $entry = $this->funds->table('journal_entries')->where('source_type', 'bill')->where('source_id', $id)->first();
        abort_if($entry === null, 404);
        $this->ledger->reverse($books, (string) $entry->id, max(now()->toDateString(), (string) $entry->entry_date), $data['reason'], $this->user($request));
        $this->funds->table('bills')->where('id', $id)->update(['voided_at' => now(), 'updated_at' => now()]);
        $this->audit->record($this->user($request), 'bill.voided', 'bill', $id, after: $data);

        return response()->json(null, 204);
    }

    private function managed(string $property, string $date): bool
    {
        $current = fn (string $table) => $this->funds->table($table)->where('property_id', $property)->where('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->exists();

        return ! $current('head_leases') && ($current('ownerships') || $current('management_agreements'));
    }

    /** @return \stdClass */
    private function bill(string $id): object
    {
        $bill = $this->funds->table('bills')->where('id', $id)->first();
        abort_if($bill === null, 404);

        /** @var \stdClass $bill */
        return $bill;
    }

    private function owed(object $bill): int
    {
        /** @var \stdClass $bill */
        return $bill->voided_at !== null ? 0
            : (int) $bill->amount - (int) $this->funds->table('bill_payments')->where('bill_id', $bill->id)->sum('amount');
    }

    /** @return array<string, mixed> */
    private function present(object $bill): array
    {
        /** @var \stdClass $bill */
        $owed = $this->owed($bill);

        return ['id' => $bill->id, 'payee' => $bill->payee, 'reference' => $bill->reference, 'description' => $bill->description,
            'issued_on' => $bill->dated_on, 'due_on' => $bill->due_on, 'managed' => (bool) $bill->managed,
            'property_id' => $bill->property_id, 'amount' => $this->money($bill->amount, $bill->currency),
            'outstanding' => $this->money($owed, $bill->currency),
            'status' => $bill->voided_at !== null ? 'void' : ($owed === 0 ? 'paid' : 'open')];
    }
}
