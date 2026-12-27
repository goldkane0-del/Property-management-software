<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Building;
use App\Models\Property;
use App\Models\Unit;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Leasing\Occupancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Buildings and units. Each is reached through a property the member can see. */
final class UnitController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $scope,
        private readonly Audit $audit,
    ) {}

    public function storeBuilding(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->open($request, $propertyId);
        $data = $request->validate(['name' => ['required', 'string', 'max:100',
            Rule::unique('buildings', 'name')->where('organisation_id', $this->context->organisationId())->where('property_id', $property->id)]]);
        $building = Building::create(['property_id' => $property->id, 'name' => $data['name']]);
        $this->log($request, 'building.created', 'building', $building->id, null, $data);

        return response()->json(['data' => ['id' => $building->id, 'name' => $building->name]], 201);
    }

    public function destroyBuilding(Request $request, string $id): JsonResponse
    {
        $building = Building::query()->findOrFail($id);
        $this->open($request, $building->property_id);
        abort_if(Unit::query()->where('building_id', $building->id)->exists(), 409, 'This building still has units.');
        $building->delete();
        $this->log($request, 'building.deleted', 'building', $building->id, ['name' => $building->name], null);

        return response()->json(null, 204);
    }

    public function store(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->open($request, $propertyId);
        $data = $this->validated($request, $property);
        $unit = Unit::create($data + ['property_id' => $property->id]);
        $this->log($request, 'unit.created', 'unit', $unit->id, null, $data);

        return response()->json(['data' => self::present($unit)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $unit = Unit::query()->whereNull('archived_at')->findOrFail($id);
        $data = $this->validated($request, $this->open($request, $unit->property_id), $unit->id);
        $before = $unit->only(array_keys($data));
        $unit->update($data);
        $this->log($request, 'unit.updated', 'unit', $unit->id, $before, $data);

        return response()->json(['data' => self::present($unit->refresh())]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $unit = Unit::query()->whereNull('archived_at')->findOrFail($id);
        $this->open($request, $unit->property_id);
        abort_if(DB::table('leases')->where('organisation_id', $this->context->organisationId())->where('unit_id', $unit->id)
            ->where('status', '<>', 'draft')->whereRaw("coalesce(terminated_on, ends_on, 'infinity') >= ?", [now()->toDateString()])
            ->exists(), 409, 'This unit has a current or future lease.');
        $unit->update(['archived_at' => now()]);
        $this->log($request, 'unit.archived', 'unit', $unit->id, ['number' => $unit->number], null);

        return response()->json(null, 204);
    }

    public function history(Request $request, string $id): JsonResponse
    {
        $unit = Unit::query()->findOrFail($id);
        $this->scope->find($request, $unit->property_id);

        return response()->json(['data' => DB::table('audit_logs as a')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.organisation_id', $this->context->organisationId())->where('a.subject_id', $unit->id)
            ->orderByDesc('a.created_at')->orderByDesc('a.id')->limit(50)
            ->get(['a.id', 'a.action', 'u.name as user_name', 'a.created_at'])]);
    }

    /** @return array<string, mixed> */
    public static function present(Unit $unit): array
    {
        $status = Unit::query()->whereKey($unit->id)->selectRaw(Occupancy::SQL.' as effective', Occupancy::bindings())->value('effective');

        return $unit->only(['id', 'property_id', 'building_id', 'number', 'type', 'size', 'size_unit', 'bedrooms', 'status'])
            + ['occupancy' => (string) $status];
    }

    private function open(Request $request, string $propertyId): Property
    {
        $property = $this->scope->find($request, $propertyId);
        abort_if($property->archived_at !== null, 409, 'Restore this property before changing it.');

        return $property;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Property $property, ?string $ignore = null): array
    {
        $organisation = $this->context->organisationId();

        return $request->validate([
            'number' => ['required', 'string', 'max:32', Rule::unique('units', 'number')
                ->where('organisation_id', $organisation)->where('property_id', $property->id)->ignore($ignore)],
            'type' => ['required', 'string', 'max:32'],
            'building_id' => ['bail', 'present', 'nullable', 'uuid',
                Rule::exists('buildings', 'id')->where('organisation_id', $organisation)->where('property_id', $property->id)],
            'size' => ['present', 'nullable', 'decimal:0,2', 'gt:0', 'max:9999999999', 'required_with:size_unit'],
            'size_unit' => ['present', 'nullable', Rule::in(['sqm', 'sqft']), 'required_with:size'],
            'bedrooms' => ['present', 'nullable', 'integer', 'min:0', 'max:100'],
            'status' => ['required', Rule::in(['vacant', 'occupied', 'unavailable'])],
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(Request $request, string $action, string $type, string $id, ?array $before, ?array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, $type, $id, $before, $after);
    }
}
