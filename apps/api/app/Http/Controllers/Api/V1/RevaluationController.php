<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\HandlesMoney;
use App\Support\Accounting\Conversion;
use App\Support\Accounting\Ledger;
use App\Support\Audit\Audit;
use App\Support\Banking\Funds;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Period-end exchange differences on money still open in other currencies, posted at the closing
 * rate and reversed the next day. Client cash and what is owed from it cancel each other out.
 */
final class RevaluationController
{
    use HandlesMoney;

    private const ROLES = ['trust_bank', 'operating_bank', 'gateway_clearing', 'tenant_receivable', 'deposit_uncollected',
        'owner_rent_uncollected', 'owner_funds', 'deposits_held', 'tenant_credit', 'accounts_payable', 'tax_payable'];

    public function __construct(private readonly Funds $funds, private readonly Ledger $ledger, private readonly Audit $audit) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['books_id' => ['required', 'uuid'], 'as_of' => ['required', 'date_format:Y-m-d', 'before:today']]);
        $books = $this->books($data['books_id']);
        abort_if($this->funds->table('revaluations')->where('books_id', $books->id)->where('as_of', $data['as_of'])->exists(), 409,
            'These books were already revalued at that date.');
        $date = $data['as_of'];
        $lines = [];
        foreach ($this->funds->currencies($books) as $currency) {
            if ($currency === $books->base_currency) {
                continue;
            }
            $rate = $this->funds->table('exchange_rates')->where('from_currency', $currency)->where('to_currency', $books->base_currency)
                ->where('type', 'closing')->where('rate_date', '<=', $date)->orderByDesc('rate_date')->orderByDesc('created_at')->value('rate');
            if (! is_numeric($rate)) {
                throw ValidationException::withMessages(['as_of' => "Add a closing rate from {$currency} to {$books->base_currency} first."]);
            }
            $rate = (string) $rate;
            $total = 0;
            $seen = [];
            foreach (self::ROLES as $role) {
                $rows = $this->funds->lines($books, $role, $currency, until: $date)->groupBy('l.account_id')
                    ->selectRaw('l.account_id, sum(l.amount) as amount, sum(l.base_amount) as base')->get();
                foreach ($rows as $row) {
                    /** @var \stdClass $row */
                    if (isset($seen[$row->account_id])) {
                        continue;
                    }
                    $seen[$row->account_id] = true;
                    $difference = Conversion::toBase((int) $row->amount, $currency, $books->base_currency, $rate, $books->rounding) - (int) $row->base;
                    if ($difference !== 0) {
                        $lines[] = ['account_id' => (string) $row->account_id, 'currency' => $currency, 'amount' => 0,
                            'base_amount' => $difference, 'rate' => $rate];
                        $total += $difference;
                    }
                }
            }
            if ($total !== 0) {
                $lines[] = ['account_id' => $this->ledger->account($books, $total > 0 ? 'fx_gain' : 'fx_loss', $date),
                    'currency' => $currency, 'amount' => 0, 'base_amount' => -$total, 'rate' => $rate];
            }
        }
        $id = $this->funds->insert('revaluations', ['books_id' => $books->id, 'as_of' => $date, 'created_by' => $this->user($request)]);
        if ($lines !== []) {
            $entry = $this->ledger->post($books, $date, "Revaluation at {$date}", $lines,
                ['type' => 'revaluation', 'id' => $id, 'event' => 'revaluation'], $this->user($request));
            $this->ledger->reverse($books, $entry, CarbonImmutable::parse($date)->addDay()->toDateString(), 'Reverses the revaluation', $this->user($request));
        }
        $this->audit->record($this->user($request), 'books.revalued', 'books', $books->id, after: $data);

        return response()->json(['data' => ['lines' => count($lines)]], 201);
    }
}
