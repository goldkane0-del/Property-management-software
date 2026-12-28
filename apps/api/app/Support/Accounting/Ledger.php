<?php

namespace App\Support\Accounting;

use App\Models\Books;
use App\Support\Database\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of journal entries. It runs inside the caller's transaction, so the business
 * record, its entry and the audit record commit together. The database checks the result again.
 */
final class Ledger
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  list<array{account_id: string, amount: int, property_id?: ?string, unit_id?: ?string, lease_id?: ?string, party_id?: ?string, currency?: ?string, rate?: numeric-string, base_amount?: int}>  $lines
     *                                                                                                                                                                                                               Debits are positive, credits negative.
     * @param  array{type: string, id: string, event: string, hash?: ?string}  $source
     */
    public function post(Books $books, string $date, string $description, array $lines, array $source, string $userId): string
    {
        $this->open($books, $date);
        $rates = [];
        $rows = [];
        $sums = [];
        $baseSums = [];
        foreach ($lines as $line) {
            $currency = $line['currency'] ?? $books->base_currency;
            // A line settling an earlier record brings that record's rate and value with it.
            $rate = $line['rate'] ?? ($rates[$currency] ??= $this->rate($books, $currency, $date));
            $base = $line['base_amount'] ?? Conversion::toBase($line['amount'], $currency, $books->base_currency, $rate, $books->rounding);
            $sums[$currency] = ($sums[$currency] ?? 0) + $line['amount'];
            $baseSums[$currency] = ($baseSums[$currency] ?? 0) + $base;
            $rows[] = ['account_id' => $line['account_id'], 'currency' => $currency, 'amount' => $line['amount'],
                'base_amount' => $base, 'rate' => $rate, 'property_id' => $line['property_id'] ?? null,
                'unit_id' => $line['unit_id'] ?? null, 'lease_id' => $line['lease_id'] ?? null,
                'party_id' => $line['party_id'] ?? null];
        }
        if (count($rows) < 2 || array_filter($sums) !== []) {
            throw ValidationException::withMessages(['lines' => 'Debits and credits must be equal in each currency.']);
        }
        // Converting line by line can leave a few minor units over. The largest line takes them.
        foreach (array_filter($baseSums) as $currency => $over) {
            $largest = null;
            foreach ($rows as $i => $row) {
                if ($row['currency'] === $currency && ($largest === null || abs($row['amount']) > abs($rows[$largest]['amount']))) {
                    $largest = $i;
                }
            }
            $rows[(int) $largest]['base_amount'] -= $over;
        }

        return $this->write($books, $date, $description, $rows, $source, $userId);
    }

    /**
     * Posts what a business event means under the posting rules in force on that date.
     *
     * @param  array{property_id?: ?string, unit_id?: ?string, lease_id?: ?string, party_id?: ?string}  $about
     */
    public function postEvent(Books $books, string $event, int $amount, string $currency, string $date, string $description, array $about, string $sourceType, string $sourceId, string $userId): string
    {
        [$debit, $credit] = $this->rule($books, $event, $date);

        return $this->post($books, $date, $description, [
            ['account_id' => $this->account($books, $debit, $date), 'amount' => $amount, 'currency' => $currency] + $about,
            ['account_id' => $this->account($books, $credit, $date), 'amount' => -$amount, 'currency' => $currency] + $about,
        ], ['type' => $sourceType, 'id' => $sourceId, 'event' => $event], $userId);
    }

    /** Cancels an entry with its mirror image, at the same rates. The original stays. */
    public function reverse(Books $books, string $entryId, string $date, string $reason, string $userId): string
    {
        $organisation = $this->context->organisationId();
        $entry = DB::table('journal_entries')->where('organisation_id', $organisation)
            ->where('books_id', $books->id)->where('id', $entryId)->first();
        abort_if($entry === null, 404);
        abort_if($entry->reversal_of !== null, 409, 'A reversal cannot itself be reversed. Post a new entry.');
        // Holding the books row makes two reversals of one entry wait for each other.
        DB::table('books')->where('id', $books->id)->lockForUpdate()->first();
        abort_if(DB::table('journal_entries')->where('organisation_id', $organisation)->where('reversal_of', $entryId)->exists(),
            409, 'This entry has already been reversed.');
        if ($date < $entry->entry_date) {
            throw ValidationException::withMessages(['date' => "A reversal cannot be dated before {$entry->entry_date}."]);
        }
        $this->open($books, $date);
        $rows = DB::table('journal_lines')->where('organisation_id', $organisation)->where('entry_id', $entryId)->get()
            ->map(fn (object $line) => ['account_id' => $line->account_id, 'currency' => $line->currency,
                'amount' => -(int) $line->amount, 'base_amount' => -(int) $line->base_amount, 'rate' => $line->rate,
                'property_id' => $line->property_id, 'unit_id' => $line->unit_id, 'lease_id' => $line->lease_id,
                'party_id' => $line->party_id])->all();

        return $this->write($books, $date, 'Reversal: '.mb_substr((string) $entry->description, 0, 240), array_values($rows),
            ['type' => 'reversal', 'id' => $entryId, 'event' => 'reversal'], $userId, $entryId, $reason);
    }

    /** The account playing a role on a date. */
    public function account(Books $books, string $role, string $date): string
    {
        $account = DB::table('account_mappings')->where('organisation_id', $this->context->organisationId())
            ->where('books_id', $books->id)->where('role', $role)->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')->value('account_id');
        if (! is_string($account)) {
            throw ValidationException::withMessages(['role' => "No account is set for {$role} on {$date}."]);
        }

        return $account;
    }

    /** @return array{string, string} */
    public function rule(Books $books, string $event, string $date): array
    {
        $override = DB::table('posting_rules')->where('organisation_id', $this->context->organisationId())
            ->where('books_id', $books->id)->where('event', $event)->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')->first();
        if ($override !== null) {
            return [(string) $override->debit_role, (string) $override->credit_role];
        }

        return Chart::RULES[$event] ?? throw new \InvalidArgumentException("Unknown accounting event: {$event}");
    }

    /** A clear message before the database would refuse. */
    private function open(Books $books, string $date): void
    {
        $closed = DB::table('accounting_periods')->where('organisation_id', $this->context->organisationId())
            ->where('books_id', $books->id)->where('status', 'closed')
            ->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->exists();
        if ($closed) {
            throw ValidationException::withMessages(['date' => 'That date is in a closed period.']);
        }
    }

    /** @return numeric-string The latest spot rate on or before the date. */
    public function rate(Books $books, string $currency, string $date): string
    {
        if ($currency === $books->base_currency) {
            return '1';
        }
        $rate = DB::table('exchange_rates')->where('organisation_id', $this->context->organisationId())
            ->where('from_currency', $currency)->where('to_currency', $books->base_currency)->where('type', 'spot')
            ->where('rate_date', '<=', $date)->orderByDesc('rate_date')->orderByDesc('created_at')->value('rate');
        if (! is_numeric($rate)) {
            throw ValidationException::withMessages(['currency' => "Add a spot rate from {$currency} to {$books->base_currency} on or before {$date}."]);
        }

        return (string) $rate;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array{type: string, id: string, event: string, hash?: ?string}  $source
     */
    private function write(Books $books, string $date, string $description, array $rows, array $source, string $userId, ?string $reversalOf = null, ?string $reason = null): string
    {
        $organisation = $this->context->organisationId();
        // Takes the next number and holds the books until commit, so numbers have no gaps.
        $number = DB::selectOne('update books set next_number = next_number + 1 where id = ? returning next_number - 1 as number', [$books->id]);
        $id = (string) Str::uuid7();
        try {
            DB::table('journal_entries')->insert([
                'id' => $id, 'organisation_id' => $organisation, 'books_id' => $books->id, 'number' => $number->number,
                'entry_date' => $date, 'description' => $description, 'source_type' => $source['type'],
                'source_id' => $source['id'], 'source_event' => $source['event'], 'request_hash' => $source['hash'] ?? null,
                'reversal_of' => $reversalOf, 'reason' => $reason, 'created_by' => $userId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $error) {
            abort_if($error->getCode() === '23505', 409, 'This has already been posted.');
            throw $error;
        }
        foreach ($rows as $row) {
            DB::table('journal_lines')->insert($row + [
                'id' => (string) Str::uuid7(), 'organisation_id' => $organisation, 'entry_id' => $id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }
}
