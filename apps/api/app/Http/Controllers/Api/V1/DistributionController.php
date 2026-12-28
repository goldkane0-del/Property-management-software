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
use Illuminate\Validation\ValidationException;

/**
 * Paying owners what is held for them, less each property's reserve. A distribution is prepared,
 * then approved; with two-person approval on, by someone else. Nothing is posted until then.
 * The bank transfer itself is made at the bank.
 */
final class DistributionController
{
    use HandlesMoney;

    public function __construct(private readonly Funds $funds, private readonly Ledger $ledger, private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['books_id' => ['required', 'uuid']]);
        $books = Books::query()->findOrFail($data['books_id']);
        $rows = $this->funds->table('distributions')->where('books_id', $books->id)->orderByDesc('dated_on')
            ->orderByDesc('distributions.id')->limit(100)->get();
        $properties = Property::query()->where('legal_entity_id', $books->legal_entity_id)->orderBy('name')->get();
        $names = $properties->pluck('name', 'id');
        $available = [];
        foreach ($properties as $property) {
            foreach ($this->funds->currencies($books) as $currency) {
                $amount = $this->available($books, $property->id, $currency, now()->toDateString());
                if ($amount > 0) {
                    $available[] = ['property_id' => $property->id, 'property' => (string) $property->getAttribute('name'),
                        'amount' => $this->money($amount, $currency)];
                }
            }
        }

        return response()->json(['data' => [
            'two_person' => (bool) $books->getAttribute('two_person_distributions'),
            'available' => $available,
            'distributions' => $rows->map(fn (\stdClass $row) => [
                'id' => $row->id, 'property' => (string) ($names[$row->property_id] ?? ''), 'date' => $row->dated_on,
                'amount' => $this->money($row->amount, $row->currency), 'status' => $row->status,
                'mine' => $row->created_by === $this->user($request),
                'owners' => $this->funds->table('distribution_items')->join('owners', 'owners.id', '=', 'distribution_items.owner_id')
                    ->join('parties', 'parties.id', '=', 'owners.party_id')->where('distribution_id', $row->id)->orderBy('parties.name')
                    ->get(['parties.name', 'distribution_items.amount'])
                    ->map(fn (\stdClass $item) => ['name' => $item->name, 'amount' => $this->money($item->amount, $row->currency)])->all(),
            ]),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'], 'property_id' => ['required', 'uuid'], 'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'string', 'max:24'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $books = $this->books($data['books_id']);
        [$key, $hash, $earlier] = $this->repeat($request, 'distributions', $data);
        if ($earlier !== null) {
            return response()->json(['data' => ['id' => $earlier->id]]);
        }
        $property = Property::query()->where('legal_entity_id', $books->legal_entity_id)->findOrFail($data['property_id']);
        $currency = $data['currency'];
        $amount = $this->amount('amount', $data['amount'], $currency);
        if ($amount > $this->available($books, $property->id, $currency, $data['date'])) {
            throw ValidationException::withMessages(['amount' => 'This is more than can be paid out after the reserve.']);
        }
        $shares = $this->shares($property->id, $data['date']);
        $base = $this->funds->carried($books, 'owner_funds', $currency, $amount, property: $property->id);
        $id = $this->funds->insert('distributions', ['books_id' => $books->id, 'property_id' => $property->id, 'dated_on' => $data['date'],
            'currency' => $currency, 'amount' => $amount, 'base_amount' => $base, 'status' => 'prepared',
            'request_key' => $key, 'request_hash' => $hash, 'created_by' => $this->user($request)]);
        $left = $amount;
        $parts = [];
        foreach ($shares as $owner => $share) {
            $parts[$owner] = intdiv($amount * $share, 10000);
            $left -= $parts[$owner];
        }
        // Minor units left by rounding go to the largest share.
        arsort($shares);
        $parts[array_key_first($shares)] += $left;
        foreach ($parts as $owner => $part) {
            $this->funds->insert('distribution_items', ['distribution_id' => $id, 'owner_id' => $owner, 'amount' => $part]);
        }
        $this->audit->record($this->user($request), 'distribution.prepared', 'distribution', $id, after: $data);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        [$books, $row] = $this->prepared($id);
        abort_if($books->getAttribute('two_person_distributions') && $row->created_by === $this->user($request), 403,
            'Someone other than the person who prepared it must approve this.');
        // The money may have been spent since it was prepared.
        abort_if((int) $row->amount > -$this->funds->balance($books, 'owner_funds', $row->currency, property: $row->property_id), 409,
            'The owner funds are now lower than this amount.');
        [$debit, $credit] = $this->ledger->rule($books, 'managed.owner_distribution', $row->dated_on);
        $line = ['currency' => $row->currency, 'property_id' => $row->property_id,
            'rate' => number_format((int) $row->base_amount / (int) $row->amount, 10, '.', '')];
        $this->ledger->post($books, $row->dated_on, 'Owner distribution', [
            ['account_id' => $this->ledger->account($books, $debit, $row->dated_on), 'amount' => (int) $row->amount, 'base_amount' => (int) $row->base_amount] + $line,
            ['account_id' => $this->ledger->account($books, $credit, $row->dated_on), 'amount' => -(int) $row->amount, 'base_amount' => -(int) $row->base_amount] + $line,
        ], ['type' => 'distribution', 'id' => $id, 'event' => 'managed.owner_distribution'], $this->user($request));
        $this->funds->table('distributions')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $this->user($request), 'updated_at' => now()]);
        $this->audit->record($this->user($request), 'distribution.approved', 'distribution', $id);

        return response()->json(null, 204);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $this->prepared($id);
        $this->funds->table('distributions')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
        $this->audit->record($this->user($request), 'distribution.cancelled', 'distribution', $id);

        return response()->json(null, 204);
    }

    /** @return array{Books, \stdClass} */
    private function prepared(string $id): array
    {
        $find = fn () => $this->funds->table('distributions')->where('id', $id)->first() ?? abort(404);
        $books = $this->books((string) $find()->books_id);
        $row = $find();
        abort_unless($row->status === 'prepared', 409, "This distribution is already {$row->status}.");

        /** @var \stdClass $row */
        return [$books, $row];
    }

    /** Held for the property, less its reserve and what is already waiting for approval. */
    private function available(Books $books, string $property, string $currency, string $date): int
    {
        $held = -$this->funds->balance($books, 'owner_funds', $currency, property: $property);
        $reserve = (int) $this->funds->table('management_agreements')->where('property_id', $property)->where('currency', $currency)
            ->where('starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))
            ->value('reserve_amount');
        $waiting = (int) $this->funds->table('distributions')->where('books_id', $books->id)->where('property_id', $property)
            ->where('currency', $currency)->where('status', 'prepared')->sum('amount');

        return $held - $reserve - $waiting;
    }

    /** @return non-empty-array<string, int> Owner => share in hundredths of a percent. */
    private function shares(string $property, string $date): array
    {
        $current = fn (string $table) => $this->funds->table($table)->where('property_id', $property)->where('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->get();
        $shares = [];
        foreach ($current('ownerships') as $row) {
            $shares[(string) $row->owner_id] = ($shares[(string) $row->owner_id] ?? 0) + (int) $row->share_bps;
        }
        if ($shares === []) {
            foreach ($current('management_agreements') as $row) {
                $shares = [(string) $row->owner_id => 10000];
            }
        }
        if ($shares === [] || array_sum($shares) !== 10000) {
            throw ValidationException::withMessages(['property_id' => 'Record owners whose shares total 100% on that date first.']);
        }

        return $shares;
    }
}
