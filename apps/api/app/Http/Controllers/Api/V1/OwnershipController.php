<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Property;
use App\Support\Access\Permissions;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Money\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/**
 * Who holds a property: ownership shares, management agreements and head leases. Every write
 * locks the property first, so two people cannot together break the rules.
 */
final class OwnershipController
{
    private const TABLES = [
        'ownerships' => 'ownership',
        'agreements' => 'management_agreement',
        'head-leases' => 'head_lease',
    ];

    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $scope,
        private readonly Audit $audit,
    ) {}

    public function show(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->scope->find($request, $propertyId);
        $today = now()->toDateString();
        $ownerships = $this->list('ownerships', $property);
        $headLeases = $this->list('head_leases', $property);
        $active = fn (object $row): bool => $row->starts_on <= $today && ($row->ends_on === null || $row->ends_on >= $today);
        $current = $ownerships->filter($active);

        return response()->json(['data' => [
            // Worked out from the records, so it cannot disagree with them.
            'structure' => match (true) {
                $headLeases->contains($active) => 'head_lease',
                $current->isEmpty() => 'company',
                $current->count() === 1 && (int) $current->first()?->share_bps === 10000 => 'sole_owner',
                default => 'co_owned',
            },
            'ownerships' => $ownerships->map(fn (object $row) => $this->dated($row) + ['share_bps' => (int) $row->share_bps]),
            'agreements' => $this->list('management_agreements', $property)->map(fn (object $row) => $this->dated($row) + [
                'fee_basis' => $row->fee_basis,
                'fee_rate_bps' => $row->fee_rate_bps === null ? null : (int) $row->fee_rate_bps,
                'fee' => $row->fee_amount === null ? null : $this->money($row->fee_amount, $row->currency),
                'reserve' => $this->money($row->reserve_amount, $row->currency),
                'approval_limit' => $this->money($row->approval_limit, $row->currency),
            ]),
            'head_leases' => $headLeases->map(fn (object $row) => $this->dated($row) + [
                'rent' => $this->money($row->rent_amount, $row->currency),
                'frequency' => $row->frequency,
            ]),
        ]]);
    }

    public function storeOwnership(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->lock($request, $propertyId);
        $data = $this->validated($request, ['share' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/']]);
        [$whole, $fraction] = array_pad(explode('.', (string) $data['share']), 2, '');
        $bps = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        if ($bps < 1 || $bps > 10000) {
            throw ValidationException::withMessages(['share' => 'Enter a share above 0 and no more than 100.']);
        }

        $overlapping = $this->overlapping('ownerships', $property, $data['starts_on'], $data['ends_on'])->get();
        if ($overlapping->contains('owner_id', $data['owner_id'])) {
            throw ValidationException::withMessages(['owner_id' => 'This owner already has a share in that period. End it first.']);
        }
        // The total can only rise on the day a share starts, so those are the days to check.
        $days = $overlapping->pluck('starts_on')->filter(fn (string $day) => $day > $data['starts_on'])
            ->push($data['starts_on']);
        foreach ($days as $day) {
            $held = (int) $overlapping->filter(fn (object $row) => $row->starts_on <= $day
                && ($row->ends_on === null || $row->ends_on >= $day))->sum('share_bps');
            if ($held + $bps > 10000) {
                $free = number_format((10000 - $held) / 100, 2);
                throw ValidationException::withMessages(['share' => "Only {$free}% is unassigned on {$day}."]);
            }
        }

        return $this->insert($request, 'ownerships', $property, $data, ['share_bps' => $bps]);
    }

    public function storeAgreement(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->lock($request, $propertyId);
        $data = $this->validated($request, [
            'fee_basis' => ['required', Rule::in(['rent_collected', 'rent_invoiced', 'flat_monthly', 'per_unit_monthly'])],
            'fee_rate' => ['present', 'nullable', 'regex:/^\d{1,2}(\.\d{1,2})?$/'],
            'fee_amount' => ['present', 'nullable', 'string', 'max:24'],
            'reserve_amount' => ['present', 'nullable', 'string', 'max:24'],
            'approval_limit' => ['present', 'nullable', 'string', 'max:24'],
        ]);
        $percentage = in_array($data['fee_basis'], ['rent_collected', 'rent_invoiced'], true);
        if ($percentage && $data['fee_rate'] === null) {
            throw ValidationException::withMessages(['fee_rate' => 'Enter the fee as a percentage.']);
        }
        if (! $percentage && $data['fee_amount'] === null) {
            throw ValidationException::withMessages(['fee_amount' => 'Enter the fee amount.']);
        }
        if ($this->overlapping('management_agreements', $property, $data['starts_on'], $data['ends_on'])->exists()) {
            throw ValidationException::withMessages(['starts_on' => 'Another agreement covers part of that period.']);
        }
        $owns = $this->overlapping('ownerships', $property, $data['starts_on'], $data['ends_on'])
            ->where('owner_id', $data['owner_id'])->exists();
        if (! $owns) {
            throw ValidationException::withMessages(['owner_id' => 'Record this owner’s share for that period first.']);
        }

        return $this->insert($request, 'management_agreements', $property, $data, [
            'fee_basis' => $data['fee_basis'],
            'fee_rate_bps' => $percentage ? (int) round((float) $data['fee_rate'] * 100) : null,
            'fee_amount' => $percentage ? null : $this->parse('fee_amount', $data['fee_amount'], $property),
            'reserve_amount' => $this->parse('reserve_amount', $data['reserve_amount'] ?? '0', $property),
            'approval_limit' => $this->parse('approval_limit', $data['approval_limit'] ?? '0', $property),
            'currency' => $property->currency,
        ]);
    }

    public function storeHeadLease(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->lock($request, $propertyId);
        $data = $this->validated($request, [
            'rent_amount' => ['required', 'string', 'max:24'],
            'frequency' => ['required', Rule::in(['monthly', 'quarterly', 'yearly'])],
        ]);
        if ($this->overlapping('head_leases', $property, $data['starts_on'], $data['ends_on'])->exists()) {
            throw ValidationException::withMessages(['starts_on' => 'Another head lease covers part of that period.']);
        }
        $rent = $this->parse('rent_amount', $data['rent_amount'], $property);
        if ($rent === 0) {
            throw ValidationException::withMessages(['rent_amount' => 'The rent must be more than zero.']);
        }

        return $this->insert($request, 'head_leases', $property, $data,
            ['rent_amount' => $rent, 'frequency' => $data['frequency'], 'currency' => $property->currency]);
    }

    /** Sets the last day of a record. History stays. */
    public function end(Request $request, string $propertyId, string $type, string $id): JsonResponse
    {
        $property = $this->lock($request, $propertyId);
        $table = self::TABLES[$type].'s';
        $row = $this->rows($table, $property)->where('id', $id)->first();
        abort_if($row === null, 404);
        $data = $request->validate(['ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$row->starts_on]]);
        // Only ever shortened: lengthening could break the share and overlap rules.
        if ($row->ends_on !== null && $data['ends_on'] > $row->ends_on) {
            throw ValidationException::withMessages(['ends_on' => "It already ends on {$row->ends_on}."]);
        }
        $this->rows($table, $property)->where('id', $id)->update(['ends_on' => $data['ends_on'], 'updated_at' => now()]);
        $this->log($request, self::TABLES[$type].'.ended', $property, $data);

        return response()->json(null, 204);
    }

    /** For records entered by mistake. The activity log keeps what was removed. */
    public function destroy(Request $request, string $propertyId, string $type, string $id): JsonResponse
    {
        $property = $this->lock($request, $propertyId);
        $table = self::TABLES[$type].'s';
        $row = $this->rows($table, $property)->where('id', $id)->first();
        abort_if($row === null, 404);
        if ($table === 'ownerships') {
            abort_if($this->overlapping('management_agreements', $property, $row->starts_on, $row->ends_on)
                ->where('owner_id', $row->owner_id)->exists(), 409, 'Remove the management agreement with this owner first.');
        }
        $this->rows($table, $property)->where('id', $id)->delete();
        $this->log($request, self::TABLES[$type].'.deleted', $property, (array) $row);

        return response()->json(null, 204);
    }

    private function lock(Request $request, string $propertyId): Property
    {
        abort_unless(in_array(Permissions::OWNERS_MANAGE, (array) $request->attributes->get('permissions'), true), 403);
        $property = $this->scope->properties($request)->lockForUpdate()->findOrFail($propertyId);
        abort_if($property->archived_at !== null, 409, 'Restore this property before changing it.');

        return $property;
    }

    private function rows(string $table, Property $property): Builder
    {
        return DB::table($table)->where('organisation_id', $this->context->organisationId())
            ->where('property_id', $property->id);
    }

    private function overlapping(string $table, Property $property, string $from, ?string $to): Builder
    {
        return $this->rows($table, $property)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('starts_on', '<=', $to));
    }

    /** @return \Illuminate\Support\Collection<int, \stdClass> */
    private function list(string $table, Property $property): \Illuminate\Support\Collection
    {
        return DB::table("{$table} as r")
            ->join('owners as o', 'o.id', '=', 'r.owner_id')->join('parties as p', 'p.id', '=', 'o.party_id')
            ->where('r.organisation_id', $this->context->organisationId())->where('r.property_id', $property->id)
            ->orderByDesc('r.starts_on')->orderBy('p.name')->get(['r.*', 'p.name as owner_name']);
    }

    /** @return array<string, mixed> */
    private function dated(object $row): array
    {
        /** @var \stdClass $row */
        return ['id' => $row->id, 'owner_id' => $row->owner_id, 'owner_name' => $row->owner_name,
            'starts_on' => $row->starts_on, 'ends_on' => $row->ends_on];
    }

    /** @return array{amount: int, currency: string} */
    private function money(int|string $amount, string $currency): array
    {
        return ['amount' => (int) $amount, 'currency' => $currency];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        return $request->validate($rules + [
            'owner_id' => ['bail', 'required', 'uuid',
                Rule::exists('owners', 'id')->where('organisation_id', $this->context->organisationId())],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['present', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);
    }

    private function parse(string $field, string $amount, Property $property): int
    {
        try {
            $money = Money::parse($amount, $property->currency);
        } catch (InvalidArgumentException|OverflowException) {
            throw ValidationException::withMessages([$field => "Enter an amount in {$property->currency}."]);
        }
        if ($money->amount < 0) {
            throw ValidationException::withMessages([$field => 'The amount cannot be negative.']);
        }

        return $money->amount;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $extra
     */
    private function insert(Request $request, string $table, Property $property, array $data, array $extra): JsonResponse
    {
        $id = (string) Str::uuid7();
        $row = $extra + [
            'owner_id' => $data['owner_id'], 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'],
        ];
        DB::table($table)->insert($row + [
            'id' => $id, 'organisation_id' => $this->context->organisationId(), 'property_id' => $property->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($request, rtrim($table, 's').'.added', $property, $row);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, Property $property, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'property', $property->id, after: $after);
    }
}
