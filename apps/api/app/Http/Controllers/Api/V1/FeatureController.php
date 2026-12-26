<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Amenity;
use App\Models\Property;
use App\Models\Unit;
use App\Models\Valuation;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Money\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/** Amenities and facilities of properties and units, and property valuations. */
final class FeatureController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $scope,
        private readonly Audit $audit,
    ) {}

    public function amenities(): JsonResponse
    {
        return response()->json(['data' => Amenity::query()->orderBy('name')->get(['id', 'name', 'kind'])]);
    }

    public function storeAmenity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100',
                Rule::unique('amenities', 'name')->where('organisation_id', $this->context->organisationId())],
            'kind' => ['required', Rule::in(['amenity', 'facility'])],
        ]);
        $amenity = Amenity::create($data);
        $this->log($request, 'amenity.created', 'amenity', $amenity->id, $data);

        return response()->json(['data' => ['id' => $amenity->id] + $data], 201);
    }

    public function show(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->scope->find($request, $propertyId);
        $links = DB::table('amenity_links')->where('organisation_id', $this->context->organisationId())
            ->where('property_id', $property->id)->get(['amenity_id', 'unit_id']);

        return response()->json(['data' => [
            'property' => $links->whereNull('unit_id')->pluck('amenity_id')->values(),
            'units' => (object) $links->whereNotNull('unit_id')->groupBy('unit_id')
                ->map(fn ($rows) => $rows->pluck('amenity_id')->values())->all(),
        ]]);
    }

    /** Replaces the amenities of the property itself, or of one of its units. */
    public function link(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->open($request, $propertyId);
        $organisation = $this->context->organisationId();
        $data = $request->validate([
            'unit_id' => ['bail', 'present', 'nullable', 'uuid',
                Rule::exists('units', 'id')->where('organisation_id', $organisation)->where('property_id', $property->id)],
            'amenity_ids' => ['present', 'array'],
            'amenity_ids.*' => ['bail', 'uuid', 'distinct', Rule::exists('amenities', 'id')->where('organisation_id', $organisation)],
        ]);

        DB::table('amenity_links')->where('organisation_id', $organisation)->where('property_id', $property->id)
            ->where(fn ($query) => $data['unit_id'] === null ? $query->whereNull('unit_id') : $query->where('unit_id', $data['unit_id']))
            ->delete();
        foreach ($data['amenity_ids'] as $amenity) {
            DB::table('amenity_links')->insert([
                'id' => (string) Str::uuid7(), 'organisation_id' => $organisation, 'amenity_id' => $amenity,
                'property_id' => $property->id, 'unit_id' => $data['unit_id'], 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->log($request, 'amenity.assigned', $data['unit_id'] === null ? 'property' : 'unit', $data['unit_id'] ?? $property->id, $data);

        return response()->json(null, 204);
    }

    public function valuations(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->scope->find($request, $propertyId);

        return response()->json(['data' => Valuation::query()->where('property_id', $property->id)
            ->orderByDesc('valued_on')->orderByDesc('id')->get()->map(fn (Valuation $v) => $this->present($v))]);
    }

    public function storeValuation(Request $request, string $propertyId): JsonResponse
    {
        $property = $this->open($request, $propertyId);
        $data = $request->validate([
            'valued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'],
            'amount' => ['required', 'string', 'max:24'],
            'note' => ['present', 'nullable', 'string', 'max:255'],
        ]);
        try {
            $money = Money::parse($data['amount'], $property->currency);
        } catch (InvalidArgumentException|OverflowException) {
            throw ValidationException::withMessages(['amount' => "Enter an amount in {$property->currency}, such as 2500000."]);
        }
        if ($money->amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'The value must be more than zero.']);
        }

        $valuation = Valuation::create([
            'property_id' => $property->id, 'valued_on' => $data['valued_on'], 'note' => $data['note'],
            'amount' => $money->amount, 'currency' => $property->currency,
        ]);
        $this->log($request, 'valuation.added', 'property', $property->id, $this->present($valuation));

        return response()->json(['data' => $this->present($valuation)], 201);
    }

    public function destroyValuation(Request $request, string $id): JsonResponse
    {
        $valuation = Valuation::query()->findOrFail($id);
        $this->open($request, $valuation->property_id);
        $valuation->delete();
        $this->log($request, 'valuation.deleted', 'property', $valuation->property_id, $this->present($valuation));

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function present(Valuation $valuation): array
    {
        return [
            'id' => $valuation->id,
            'valued_on' => substr($valuation->valued_on, 0, 10),
            'value' => ['amount' => (int) $valuation->amount, 'currency' => $valuation->currency],
            'note' => $valuation->note,
        ];
    }

    private function open(Request $request, string $propertyId): Property
    {
        $property = $this->scope->find($request, $propertyId);
        abort_if($property->archived_at !== null, 409, 'Restore this property before changing it.');

        return $property;
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, string $type, string $id, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, $type, $id, after: $after);
    }
}
