<?php

namespace App\Support\Banking;

use App\Models\Books;
use App\Support\Database\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Balances read from the ledger. "Client money" lines are those posted by an event for managed
 * property; a reversal counts as whatever it reversed.
 */
final class Funds
{
    public function __construct(private readonly TenantContext $context) {}

    public function table(string $name): Builder
    {
        return DB::table($name)->where("{$name}.organisation_id", $this->context->organisationId());
    }

    /** @param array<string, mixed> $values */
    public function insert(string $table, array $values): string
    {
        $id = (string) Str::uuid7();
        DB::table($table)->insert($values + ['id' => $id, 'organisation_id' => $this->context->organisationId(),
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Every account that has ever played the role, so remapping loses no balance. */
    public function accounts(Books $books, string $role): Builder
    {
        return $this->table('account_mappings')->where('account_mappings.books_id', $books->id)->where('role', $role)->select('account_id');
    }

    /** @param bool|null $client True for client money only, false for the company's only. */
    public function lines(Books $books, string $role, string $currency, ?bool $client = null, ?string $until = null): Builder
    {
        $query = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversal_of')
            ->where('l.organisation_id', $this->context->organisationId())->where('e.books_id', $books->id)
            ->whereIn('l.account_id', $this->accounts($books, $role))->where('l.currency', $currency);
        if ($client !== null) {
            $query->whereRaw('coalesce(o.source_event, e.source_event) '.($client ? 'like' : 'not like')." 'managed.%'");
        }
        if ($until !== null) {
            $query->where('e.entry_date', '<=', $until);
        }

        return $query;
    }

    /** Debits less credits, in the currency itself. */
    public function balance(Books $books, string $role, string $currency, ?bool $client = null, ?string $property = null, ?string $until = null): int
    {
        $query = $this->lines($books, $role, $currency, $client, $until);
        if ($property !== null) {
            $query->where('l.property_id', $property);
        }

        return (int) $query->sum('l.amount');
    }

    /** The base value that leaves with part of a balance, at the average rate it is carried at. */
    public function carried(Books $books, string $role, string $currency, int $amount, ?bool $client = null, ?string $property = null): int
    {
        if ($currency === $books->base_currency) {
            return $amount;
        }
        $query = $this->lines($books, $role, $currency, $client);
        if ($property !== null) {
            $query->where('l.property_id', $property);
        }
        $row = $query->selectRaw('coalesce(sum(l.amount), 0) as amount, coalesce(sum(l.base_amount), 0) as base')->first();
        $held = (int) ($row->amount ?? 0);
        abort_if($held === 0, 409, 'There is no balance in this currency.');

        return (int) round($amount * ((int) ($row->base ?? 0) / $held));
    }

    /** Management fees and their tax still sitting in the trust account. */
    public function feesNotMoved(Books $books, string $currency): int
    {
        $charged = (int) $this->table('management_fees')->where('books_id', $books->id)->where('currency', $currency)
            ->whereNull('reversed_at')->sum(DB::raw('amount + tax'));

        return $charged - (int) $this->table('fee_transfers')->where('books_id', $books->id)->where('currency', $currency)->sum('amount');
    }

    /** @return list<string> */
    public function currencies(Books $books): array
    {
        return $this->table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.entry_id')
            ->where('journal_entries.books_id', $books->id)->distinct()->orderBy('currency')->pluck('currency')
            ->map(fn (mixed $currency) => (string) $currency)->values()->all();
    }

    /**
     * Money held for others against what is owed to them. The difference should be nothing.
     *
     * @return array{currency: string, money: array<string, int>, owed: array<string, int>, difference: int}
     */
    public function trust(Books $books, string $currency): array
    {
        $money = [
            'trust_bank' => $this->balance($books, 'trust_bank', $currency),
            'gateway_clearing' => $this->balance($books, 'gateway_clearing', $currency, client: true),
        ];
        $owed = [
            'owner_funds' => -$this->balance($books, 'owner_funds', $currency),
            'deposits_held' => -$this->balance($books, 'deposits_held', $currency, client: true),
            'tenant_credit' => -$this->balance($books, 'tenant_credit', $currency, client: true),
            'unpaid_bills' => -$this->balance($books, 'accounts_payable', $currency, client: true),
            'exchange_clearing' => -$this->balance($books, 'fx_clearing', $currency, client: true),
            'fees_not_moved' => $this->feesNotMoved($books, $currency),
        ];

        return ['currency' => $currency, 'money' => $money, 'owed' => $owed,
            'difference' => array_sum($money) - array_sum($owed)];
    }
}
