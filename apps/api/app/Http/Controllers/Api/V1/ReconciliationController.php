<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\HandlesMoney;
use App\Models\Books;
use App\Support\Audit\Audit;
use App\Support\Banking\Funds;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Matching a bank statement to the ledger, and the trust check. A statement is reconciled when
 * every line on it is matched and its closing balance agrees with the books.
 */
final class ReconciliationController
{
    use HandlesMoney;

    public function __construct(private readonly Funds $funds, private readonly Audit $audit) {}

    public function trust(Request $request): JsonResponse
    {
        $data = $request->validate(['books_id' => ['required', 'uuid']]);
        $books = Books::query()->findOrFail($data['books_id']);

        return response()->json(['data' => array_map(function (string $currency) use ($books) {
            $trust = $this->funds->trust($books, $currency);
            $rows = fn (array $amounts) => array_map(fn (string $name, int $amount) => ['name' => $name,
                'amount' => $this->money($amount, $currency)], array_keys($amounts), array_values($amounts));

            return ['currency' => $currency, 'money' => $rows($trust['money']), 'owed' => $rows($trust['owed']),
                'difference' => $this->money($trust['difference'], $currency)];
        }, $this->funds->currencies($books))]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['books_id' => ['required', 'uuid']]);

        return response()->json(['data' => $this->funds->table('bank_statements')->join('accounts', 'accounts.id', '=', 'bank_statements.account_id')
            ->where('bank_statements.books_id', $data['books_id'])->orderByDesc('statement_date')->orderByDesc('bank_statements.id')
            ->limit(50)->get(['bank_statements.*', 'accounts.name'])->map(fn (\stdClass $row) => [
                'id' => $row->id, 'account' => $row->name, 'date' => $row->statement_date,
                'closing_balance' => $this->money($row->closing_balance, $row->currency), 'reconciled' => $row->reconciled_at !== null,
            ])]);
    }

    /** Lines are pasted as "date, amount, description", money in positive and money out negative. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'], 'account_id' => ['required', 'uuid'], 'currency' => ['required', 'string', 'size:3'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'closing_balance' => ['required', 'string', 'max:24'],
            'lines' => ['required', 'string', 'max:100000'],
        ]);
        $books = $this->books($data['books_id']);
        abort_unless($this->funds->accounts($books, 'trust_bank')->where('account_id', $data['account_id'])->exists()
            || $this->funds->accounts($books, 'operating_bank')->where('account_id', $data['account_id'])->exists(), 404);
        $signed = function (string $field, string $value) use ($data) {
            $value = trim($value);
            $negative = str_starts_with($value, '-');

            return ($negative ? -1 : 1) * $this->amount($field, ltrim($value, '-+'), $data['currency'], zero: true);
        };
        $lines = [];
        foreach (preg_split('/\R/', trim($data['lines'])) ?: [] as $number => $text) {
            $parts = array_map('trim', str_getcsv($text, ',', '"', ''));
            $day = (string) ($parts[0] ?? '');
            if (count($parts) < 3 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || $day > $data['date']) {
                throw ValidationException::withMessages(['lines' => 'Line '.($number + 1).': use date, amount, description, dated on or before the statement.']);
            }
            $lines[] = ['line_on' => $day, 'amount' => $signed('lines', (string) $parts[1]), 'description' => mb_substr((string) $parts[2], 0, 200)];
        }
        if (count($lines) > 500) {
            throw ValidationException::withMessages(['lines' => 'At most 500 lines at a time.']);
        }
        $id = $this->funds->insert('bank_statements', ['books_id' => $books->id, 'account_id' => $data['account_id'],
            'currency' => $data['currency'], 'statement_date' => $data['date'],
            'closing_balance' => $signed('closing_balance', $data['closing_balance']), 'created_by' => $this->user($request)]);
        foreach ($lines as $line) {
            $this->funds->insert('statement_lines', $line + ['statement_id' => $id]);
        }
        $this->autoMatch($this->statement($id));
        $this->audit->record($this->user($request), 'bank_statement.added', 'bank_statement', $id);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function show(string $id): JsonResponse
    {
        $statement = $this->statement($id);
        $lines = $this->funds->table('statement_lines')->where('statement_id', $id)->orderBy('line_on')->orderBy('id')->get();
        $open = $this->unmatched($statement)->orderBy('e.entry_date')->limit(500)->get(['l.id', 'e.entry_date', 'e.description', 'l.amount']);
        $money = fn (mixed $amount) => $this->money($amount, $statement->currency);

        return response()->json(['data' => [
            'id' => $statement->id, 'date' => $statement->statement_date, 'reconciled' => $statement->reconciled_at !== null,
            'closing_balance' => $money($statement->closing_balance), 'book_balance' => $money($this->bookBalance($statement)),
            'difference' => $money($this->difference($statement)),
            'lines' => $lines->map(fn (\stdClass $line) => ['id' => $line->id, 'date' => $line->line_on,
                'description' => $line->description, 'amount' => $money($line->amount), 'matched' => $line->journal_line_id !== null]),
            'unmatched' => $open->map(fn (\stdClass $line) => ['id' => $line->id, 'date' => $line->entry_date,
                'description' => $line->description, 'amount' => $money($line->amount)]),
        ]]);
    }

    /** Matches a statement line to a ledger line of the same amount, or with none, unmatches it. */
    public function match(Request $request, string $id, string $lineId): JsonResponse
    {
        $data = $request->validate(['journal_line_id' => ['present', 'nullable', 'uuid']]);
        $this->books((string) $this->statement($id)->books_id);
        $statement = $this->statement($id);
        abort_if($statement->reconciled_at !== null, 409, 'This statement is already reconciled.');
        $line = $this->funds->table('statement_lines')->where('statement_id', $id)->where('id', $lineId)->first();
        abort_if($line === null, 404);
        if ($data['journal_line_id'] !== null && ! $this->unmatched($statement)->where('l.id', $data['journal_line_id'])
            ->where('l.amount', $line->amount)->exists()) {
            throw ValidationException::withMessages(['journal_line_id' => 'Choose an unmatched ledger line of the same amount.']);
        }
        $this->funds->table('statement_lines')->where('id', $lineId)->update(['journal_line_id' => $data['journal_line_id'], 'updated_at' => now()]);

        return response()->json(null, 204);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $this->books((string) $this->statement($id)->books_id);
        $statement = $this->statement($id);
        abort_if($statement->reconciled_at !== null, 409, 'This statement is already reconciled.');
        abort_if($this->funds->table('statement_lines')->where('statement_id', $id)->whereNull('journal_line_id')->exists(), 409,
            'Match every statement line first. Post any missing bank charge or receipt in the journal.');
        abort_if($this->difference($statement) !== 0, 409, 'The closing balance does not agree with the books.');
        $this->funds->table('bank_statements')->where('id', $id)->update(['reconciled_at' => now(), 'updated_at' => now()]);
        $this->audit->record($this->user($request), 'bank_statement.reconciled', 'bank_statement', $id);

        return response()->json(null, 204);
    }

    /** @return \stdClass */
    private function statement(string $id): object
    {
        $row = $this->funds->table('bank_statements')->where('id', $id)->first();
        abort_if($row === null, 404);

        /** @var \stdClass $row */
        return $row;
    }

    /** Ledger lines on this account, up to the statement date, not yet seen at the bank. */
    private function unmatched(\stdClass $statement): Builder
    {
        return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('l.organisation_id', $statement->organisation_id)->where('l.account_id', $statement->account_id)
            ->where('l.currency', $statement->currency)->where('l.amount', '<>', 0)->where('e.entry_date', '<=', $statement->statement_date)
            ->whereNotExists(fn (Builder $q) => $q->from('statement_lines as s')->whereColumn('s.journal_line_id', 'l.id'));
    }

    private function bookBalance(\stdClass $statement): int
    {
        return (int) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('l.organisation_id', $statement->organisation_id)->where('l.account_id', $statement->account_id)
            ->where('l.currency', $statement->currency)->where('e.entry_date', '<=', $statement->statement_date)->sum('l.amount');
    }

    /** What the bank says, less the books with what has not reached the bank taken out. */
    private function difference(\stdClass $statement): int
    {
        return (int) $statement->closing_balance - ($this->bookBalance($statement) - (int) $this->unmatched($statement)->sum('l.amount'));
    }

    private function autoMatch(\stdClass $statement): void
    {
        foreach ($this->funds->table('statement_lines')->where('statement_id', $statement->id)->orderBy('line_on')->get() as $line) {
            $found = $this->unmatched($statement)->where('l.amount', $line->amount)
                ->whereRaw('abs(e.entry_date - ?::date) <= 7', [$line->line_on])
                ->orderByRaw('abs(e.entry_date - ?::date)', [$line->line_on])->value('l.id');
            if ($found !== null) {
                $this->funds->table('statement_lines')->where('id', $line->id)->update(['journal_line_id' => $found]);
            }
        }
    }
}
