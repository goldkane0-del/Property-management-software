<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\HandlesMoney;
use App\Models\Books;
use App\Models\Property;
use App\Support\Banking\Funds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What happened to the money held for each of an owner's properties in a period. */
final class OwnerStatementController
{
    use HandlesMoney;

    public function __construct(private readonly Funds $funds) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'], 'owner_id' => ['required', 'uuid'],
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $books = Books::query()->findOrFail($data['books_id']);
        abort_unless($this->funds->table('owners')->where('id', $data['owner_id'])->exists(), 404);
        $held = fn (string $table) => $this->funds->table($table)->where('owner_id', $data['owner_id'])->where('starts_on', '<=', $data['to'])
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $data['from']))->get();
        $shares = [];
        foreach ($held('management_agreements') as $row) {
            $shares[(string) $row->property_id] = 10000;
        }
        foreach ($held('ownerships') as $row) {
            $shares[(string) $row->property_id] = (int) $row->share_bps;
        }
        $sections = [];
        foreach (Property::query()->where('legal_entity_id', $books->legal_entity_id)->whereIn('id', array_keys($shares))->orderBy('name')->get() as $property) {
            foreach ($this->funds->currencies($books) as $currency) {
                $all = fn () => $this->funds->lines($books, 'owner_funds', $currency)->where('l.property_id', $property->id);
                // Shown from the owner's side: money held for them is positive.
                $opening = -(int) $all()->where('e.entry_date', '<', $data['from'])->sum('l.amount');
                $rows = $all()->whereBetween('e.entry_date', [$data['from'], $data['to']])->orderBy('e.entry_date')->orderBy('e.number')
                    ->get(['e.entry_date', 'e.description', 'l.amount']);
                if ($opening === 0 && $rows->isEmpty()) {
                    continue;
                }
                $paid = (int) $this->funds->table('distribution_items')->join('distributions as d', 'd.id', '=', 'distribution_items.distribution_id')
                    ->where('distribution_items.owner_id', $data['owner_id'])->where('d.property_id', $property->id)->where('d.currency', $currency)
                    ->where('d.status', 'approved')->whereBetween('d.dated_on', [$data['from'], $data['to']])->sum('distribution_items.amount');
                $sections[] = [
                    'property' => (string) $property->getAttribute('name'), 'share_percent' => $shares[$property->id] / 100,
                    'opening' => $this->money($opening, $currency),
                    'entries' => $rows->map(fn (\stdClass $row) => ['date' => $row->entry_date, 'description' => $row->description,
                        'amount' => $this->money(-(int) $row->amount, $currency)])->all(),
                    'closing' => $this->money($opening - (int) $rows->sum('amount'), $currency),
                    'paid_to_owner' => $this->money($paid, $currency),
                ];
            }
        }

        return response()->json(['data' => $sections]);
    }
}
