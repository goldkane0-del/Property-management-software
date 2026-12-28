<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\HandlesMoney;
use App\Models\Books;
use App\Models\Property;
use App\Support\Accounting\Ledger;
use App\Support\Audit\Audit;
use App\Support\Banking\Funds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Records what Stripe or Paystack paid into the bank and the fee they kept, taken from the
 * provider's own report. Client money and the company's are recorded separately.
 */
final class PayoutController
{
    use HandlesMoney;

    public function __construct(private readonly Funds $funds, private readonly Ledger $ledger, private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['books_id' => ['required', 'uuid']]);
        $books = Books::query()->findOrFail($data['books_id']);
        $waiting = [];
        foreach ($this->funds->currencies($books) as $currency) {
            foreach ([true, false] as $client) {
                $amount = $this->funds->balance($books, 'gateway_clearing', $currency, client: $client);
                if ($amount !== 0) {
                    $waiting[] = ['client_money' => $client, 'amount' => $this->money($amount, $currency)];
                }
            }
        }

        return response()->json(['data' => ['waiting' => $waiting, 'payouts' => $this->funds->table('payouts')->where('books_id', $books->id)
            ->orderByDesc('dated_on')->orderByDesc('payouts.id')->limit(100)->get()->map(fn (\stdClass $row) => [
                'id' => $row->id, 'date' => $row->dated_on, 'provider' => $row->provider, 'client_money' => (bool) $row->client_money,
                'amount' => $this->money($row->amount, $row->currency), 'fee' => $this->money($row->fee, $row->currency),
            ])]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'], 'provider' => ['required', Rule::in(['stripe', 'paystack'])],
            'client_money' => ['required', 'boolean'], 'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'string', 'max:24'], 'fee' => ['nullable', 'string', 'max:24'],
            'fee_bearer' => ['required', Rule::in(['company', 'owner'])], 'property_id' => ['nullable', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $books = $this->books($data['books_id']);
        [$key, $hash, $earlier] = $this->repeat($request, 'payouts', $data);
        if ($earlier !== null) {
            return response()->json(null, 200);
        }
        $currency = $data['currency'];
        $client = (bool) $data['client_money'];
        $net = $this->amount('amount', $data['amount'], $currency);
        $fee = $this->amount('fee', $data['fee'] ?? '0', $currency, zero: true);
        $owner = $fee > 0 && $data['fee_bearer'] === 'owner';
        if ($owner && (! $client || empty($data['property_id']))) {
            throw ValidationException::withMessages(['property_id' => 'Only a client money fee can be charged to an owner, and it needs a property.']);
        }
        $property = $owner ? Property::query()->where('legal_entity_id', $books->legal_entity_id)->findOrFail($data['property_id'])->id : null;
        $gross = $net + $fee;
        if ($gross > $this->funds->balance($books, 'gateway_clearing', $currency, client: $client)) {
            throw ValidationException::withMessages(['amount' => 'This is more than is waiting with the providers.']);
        }
        $date = $data['date'];
        $base = $this->funds->carried($books, 'gateway_clearing', $currency, $gross, client: $client);
        $feeBase = (int) round($base * $fee / $gross);
        $id = $this->funds->insert('payouts', ['books_id' => $books->id, 'provider' => $data['provider'], 'client_money' => $client,
            'dated_on' => $date, 'currency' => $currency, 'amount' => $net, 'base_amount' => $base - $feeBase, 'fee' => $fee,
            'fee_bearer' => $data['fee_bearer'], 'property_id' => $property, 'request_key' => $key, 'request_hash' => $hash,
            'created_by' => $this->user($request)]);
        $event = $client ? 'managed.gateway_settlement' : 'owned.gateway_settlement';
        [$bank, $clearing] = $this->ledger->rule($books, $event, $date);
        $rate = number_format($base / $gross, 10, '.', '');
        $line = fn (string $role, int $amount, int $value, ?string $on = null) => ['account_id' => $this->ledger->account($books, $role, $date),
            'currency' => $currency, 'amount' => $amount, 'base_amount' => $value, 'rate' => $rate, 'property_id' => $on];
        $lines = [$line($bank, $net, $base - $feeBase), $line($clearing, -$gross, -$base)];
        if ($owner) {
            $lines[] = $line('owner_funds', $fee, $feeBase, $property);
        } elseif ($fee > 0) {
            $lines[] = $line('gateway_fee_expense', $fee, $feeBase);
            if ($client) {
                // The company makes up the fee, so tenants' and owners' money arrives whole.
                array_push($lines, $line($bank, $fee, $feeBase), $line('operating_bank', -$fee, -$feeBase));
            }
        }
        $this->ledger->post($books, $date, ucfirst($data['provider']).' payout', $lines,
            ['type' => 'payout', 'id' => $id, 'event' => $event], $this->user($request));
        $this->audit->record($this->user($request), 'payout.recorded', 'payout', $id, after: $data);

        return response()->json(null, 201);
    }
}
