<?php

namespace App\Support\Banking;

use App\Models\Books;
use App\Models\Property;
use Illuminate\Database\Query\Builder;

/** What happened to the money held for each of an owner's properties in a period. */
final class OwnerStatements
{
    public function __construct(private readonly Funds $funds) {}

    public function table(string $name): Builder
    {
        return $this->funds->table($name);
    }

    /** @return list<array<string, mixed>> */
    public function sections(Books $books, string $owner, string $from, string $to): array
    {
        $held = fn (string $table) => $this->funds->table($table)->where('owner_id', $owner)->where('starts_on', '<=', $to)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $from))->get();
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
                $opening = -(int) $all()->where('e.entry_date', '<', $from)->sum('l.amount');
                $rows = $all()->whereBetween('e.entry_date', [$from, $to])->orderBy('e.entry_date')->orderBy('e.number')
                    ->get(['e.entry_date', 'e.description', 'l.amount']);
                if ($opening === 0 && $rows->isEmpty()) {
                    continue;
                }
                $paid = (int) $this->funds->table('distribution_items')->join('distributions as d', 'd.id', '=', 'distribution_items.distribution_id')
                    ->where('distribution_items.owner_id', $owner)->where('d.property_id', $property->id)->where('d.currency', $currency)
                    ->where('d.status', 'approved')->whereBetween('d.dated_on', [$from, $to])->sum('distribution_items.amount');
                $sections[] = [
                    'property' => (string) $property->getAttribute('name'), 'share_percent' => $shares[$property->id] / 100,
                    'opening' => $this->amount($opening, $currency),
                    'entries' => $rows->map(fn (\stdClass $row) => ['date' => $row->entry_date, 'description' => $row->description,
                        'amount' => $this->amount(-(int) $row->amount, $currency)])->all(),
                    'closing' => $this->amount($opening - (int) $rows->sum('amount'), $currency),
                    'paid_to_owner' => $this->amount($paid, $currency),
                ];
            }
        }

        return $sections;
    }

    /** @return array{amount: int, currency: string} */
    private function amount(int $amount, string $currency): array
    {
        return ['amount' => $amount, 'currency' => $currency];
    }
}
