<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Building;
use App\Models\LegalEntity;
use App\Models\Property;
use App\Models\Unit;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Leasing\Occupancy;
use App\Support\Money\Currency;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class PropertyController
{
    public const TYPES = ['residential', 'commercial', 'industrial', 'mixed_use', 'multifamily',
        'single_family', 'apartment', 'condominium', 'office', 'retail'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $scope,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'archived' => ['nullable', 'boolean']]);
        $query = $this->scope->properties($request)->orderBy('name');
        $request->boolean('archived') ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
        if (! empty($data['search'])) {
            $like = '%'.addcslashes($data['search'], '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('name', 'ilike', $like)->orWhere('city', 'ilike', $like));
        }

        $page = $query->paginate(25);
        $page->through(fn (Property $property) => $this->present($property));

        return response()->json($page);
    }

    /** Live totals for the dashboard, limited to what the member can see. */
    public function summary(Request $request): JsonResponse
    {
        $ids = $this->scope->properties($request)->whereNull('archived_at')->pluck('id');
        $units = Unit::query()->whereIn('property_id', $ids)->whereNull('archived_at')
            ->selectRaw(Occupancy::SQL.' as effective', Occupancy::bindings())->toBase()->get()->countBy('effective');

        $vacant = DB::table('units')->join('properties as p', 'p.id', '=', 'units.property_id')
            ->where('units.organisation_id', $this->context->organisationId())->whereIn('units.property_id', $ids)
            ->whereNull('units.archived_at')->whereRaw('('.Occupancy::SQL.") = 'vacant'", Occupancy::bindings())
            ->orderBy('p.name')->orderBy('units.number')->limit(10)
            ->get(['units.id', 'units.number', 'p.id as property_id', 'p.name as property_name']);

        return response()->json(['data' => [
            'vacant_units' => $vacant,
            'properties' => $ids->count(),
            'units' => (int) $units->sum(),
            'vacant' => (int) ($units['vacant'] ?? 0),
            'occupied' => (int) ($units['occupied'] ?? 0),
            'unavailable' => (int) ($units['unavailable'] ?? 0),
        ]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $property = $this->scope->find($request, $id);

        return response()->json(['data' => $this->present($property) + [
            'buildings' => Building::query()->where('property_id', $property->id)->orderBy('name')->get(['id', 'name']),
            'units' => Unit::query()->where('property_id', $property->id)->whereNull('archived_at')->orderBy('number')->get()
                ->map(fn (Unit $unit) => UnitController::present($unit)),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $entity = $request->validate(['legal_entity_id' => ['bail', 'required', 'uuid',
            Rule::exists('legal_entities', 'id')->where('organisation_id', $this->context->organisationId())]])['legal_entity_id'];
        $data = $this->validated($request);
        $currency = $request->validate(['currency' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail) {
            try {
                Currency::of((string) $value);
            } catch (InvalidArgumentException) {
                $fail('This is not a supported currency code.');
            }
        }]])['currency'] ?? LegalEntity::query()->findOrFail($entity)->base_currency;

        $property = Property::create($data + ['status' => 'active', 'legal_entity_id' => $entity, 'currency' => $currency]);
        $this->log($request, 'property.created', $property, null, $data);
        // A single-family home is a property with one unit, so a lease always has a unit.
        if ($property->type === 'single_family') {
            Unit::create(['property_id' => $property->id, 'number' => '1', 'type' => 'house', 'status' => 'vacant']);
        }

        return response()->json(['data' => $this->present($property)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $property = $this->scope->find($request, $id);
        abort_if($property->archived_at !== null, 409, 'Restore this property before changing it.');
        $data = $this->validated($request, $property->id);
        $before = $property->only(array_keys($data));
        $property->update($data);
        $this->log($request, 'property.updated', $property, $before, $data);

        return response()->json(['data' => $this->present($property)]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->setArchived($request, $id, true);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        return $this->setArchived($request, $id, false);
    }

    /** Only an empty property can be removed. One with records is archived, so history is kept. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $property = $this->scope->find($request, $id);
        abort_if(Unit::query()->where('property_id', $property->id)->exists()
            || Building::query()->where('property_id', $property->id)->exists()
            || DB::table('documents')->where('property_id', $property->id)->exists()
            || DB::table('photos')->where('property_id', $property->id)->exists()
            || DB::table('valuations')->where('property_id', $property->id)->exists()
            || DB::table('ownerships')->where('property_id', $property->id)->exists()
            || DB::table('head_leases')->where('property_id', $property->id)->exists()
            || DB::table('applications')->where('property_id', $property->id)->exists()
            || DB::table('leases')->where('property_id', $property->id)->exists()
            || DB::table('journal_lines')->where('property_id', $property->id)->exists(), 409, 'Archive this property instead: it has records.');

        foreach (['portfolio_properties', 'membership_scopes', 'amenity_links'] as $table) {
            DB::table($table)->where('organisation_id', $this->context->organisationId())->where('property_id', $property->id)->delete();
        }
        $property->delete();
        $this->log($request, 'property.deleted', $property, ['name' => $property->name], null);

        return response()->json(null, 204);
    }

    private function setArchived(Request $request, string $id, bool $archived): JsonResponse
    {
        $property = $this->scope->find($request, $id);
        $property->update(['archived_at' => $archived ? now() : null]);
        $this->log($request, $archived ? 'property.archived' : 'property.restored', $property, null, ['name' => $property->name]);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?string $ignore = null): array
    {
        $organisation = $this->context->organisationId();

        return $request->validate([
            'name' => ['required', 'string', 'max:255',
                Rule::unique('properties', 'name')->where('organisation_id', $organisation)->ignore($ignore)],
            'type' => ['required', Rule::in(self::TYPES)],
            'status' => ['sometimes', 'required', Rule::in(['active', 'under_renovation', 'inactive'])],
            'branch_id' => ['bail', 'present', 'nullable', 'uuid',
                Rule::exists('branches', 'id')->where('organisation_id', $organisation)->whereNull('archived_at')],
            'address_line' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'region' => ['present', 'nullable', 'string', 'max:100'],
            'country' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
            'postal_code' => ['present', 'nullable', 'string', 'max:32'],
            'description' => ['present', 'nullable', 'string', 'max:5000'],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Property $property): array
    {
        $units = Unit::query()->where('property_id', $property->id)->whereNull('archived_at');

        return $property->only(['id', 'legal_entity_id', 'branch_id', 'name', 'type', 'currency', 'address_line',
            'city', 'region', 'country', 'postal_code', 'description', 'status']) + [
                'archived' => $property->archived_at !== null,
                'units_total' => (clone $units)->count(),
                'units_vacant' => (clone $units)->whereRaw('('.Occupancy::SQL.") = 'vacant'", Occupancy::bindings())->count(),
            ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(Request $request, string $action, Property $property, ?array $before, ?array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'property', $property->id, $before, $after);
    }
}
