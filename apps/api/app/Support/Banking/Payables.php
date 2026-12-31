<?php

namespace App\Support\Banking;

use App\Models\Books;
use App\Models\Property;
use App\Support\Accounting\Conversion;
use App\Support\Accounting\Ledger;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;

/** Records money the company owes, and posts it. Used by bills entered by hand and from work orders. */
final class Payables
{
    public function __construct(private readonly Funds $funds, private readonly Ledger $ledger) {}

    /**
     * The caller holds the books.
     *
     * @param  array{payee: string, reference: ?string, description: string, amount: int, currency: string, issued_on: string, due_on: string, account_id: ?string, request_key: string, request_hash: string}  $data
     */
    public function record(Books $books, ?Property $property, array $data, string $user): string
    {
        $date = $data['issued_on'];
        $currency = $data['currency'];
        $amount = $data['amount'];
        $managed = $property !== null && $this->managed($property->id, $date);
        $rate = $this->ledger->rate($books, $currency, $date);
        $base = Conversion::toBase($amount, $currency, $books->base_currency, $rate, $books->rounding);
        $account = null;
        if ($managed) {
            [$debit, $credit] = $this->ledger->rule($books, 'managed.repair_billed', $date);
            $debit = $this->ledger->account($books, $debit, $date);
        } else {
            $account = $this->funds->table('accounts')->where('books_id', $books->id)->where('type', 'expense')
                ->whereNull('archived_at')->where('id', (string) $data['account_id'])->value('id');
            if ($account === null) {
                throw ValidationException::withMessages(['account_id' => 'Choose an expense account.']);
            }
            $debit = (string) $account;
            $credit = 'accounts_payable';
        }
        $id = $this->funds->insert('bills', [
            'books_id' => $books->id, 'property_id' => $property?->id, 'account_id' => $account, 'managed' => $managed,
            'payee' => $data['payee'], 'reference' => $data['reference'], 'description' => mb_substr($data['description'], 0, 200),
            'dated_on' => $date, 'due_on' => $data['due_on'], 'currency' => $currency, 'amount' => $amount,
            'base_amount' => $base, 'rate' => $rate, 'request_key' => $data['request_key'], 'request_hash' => $data['request_hash'],
            'created_by' => $user,
        ]);
        $line = ['currency' => $currency, 'rate' => $rate, 'property_id' => $property?->id];
        $this->ledger->post($books, $date, mb_substr("Bill from {$data['payee']}: {$data['description']}", 0, 240), [
            ['account_id' => $debit, 'amount' => $amount, 'base_amount' => $base] + $line,
            ['account_id' => $this->ledger->account($books, $credit, $date), 'amount' => -$amount, 'base_amount' => -$base] + $line,
        ], ['type' => 'bill', 'id' => $id, 'event' => $managed ? 'managed.repair_billed' : 'owned.bill'], $user);

        return $id;
    }

    /** Held for an owner if one is recorded; a head lease or no owner means the company's own. */
    private function managed(string $property, string $date): bool
    {
        $current = fn (string $table) => $this->funds->table($table)->where('property_id', $property)->where('starts_on', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->exists();

        return ! $current('head_leases') && ($current('ownerships') || $current('management_agreements'));
    }
}
