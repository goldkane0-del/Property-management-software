<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\LegalEntity;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Money\Currency;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class LegalEntityController
{
    public function index(): JsonResponse
    {
        return response()->json(LegalEntity::query()->orderBy('name')->paginate(25, ['id', 'name', 'country', 'base_currency']));
    }

    public function store(Request $request, TenantContext $context, Audit $audit): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255',
                Rule::unique('legal_entities', 'name')->where('organisation_id', $context->organisationId())],
            'country' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
            'base_currency' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) {
                try {
                    Currency::of((string) $value);
                } catch (InvalidArgumentException) {
                    $fail('This is not a supported currency code.');
                }
            }],
        ]);

        $entity = LegalEntity::create($data);
        $audit->record((string) $request->user()?->getAuthIdentifier(), 'legal_entity.created', 'legal_entity', $entity->id, after: $data);

        return response()->json(['data' => ['id' => $entity->id] + $data], 201);
    }

    /** The base currency is fixed at creation: the books will be kept in it. */
    public function update(Request $request, string $id, TenantContext $context, Audit $audit): JsonResponse
    {
        $entity = LegalEntity::query()->findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255',
                Rule::unique('legal_entities', 'name')->where('organisation_id', $context->organisationId())->ignore($entity->id)],
            'country' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
        ]);
        $before = ['name' => $entity->name, 'country' => $entity->country];
        $entity->update($data);
        $audit->record((string) $request->user()?->getAuthIdentifier(), 'legal_entity.updated', 'legal_entity', $entity->id, $before, $data);

        return response()->json(['data' => [
            'id' => $entity->id, 'name' => $entity->name, 'country' => $entity->country, 'base_currency' => $entity->base_currency,
        ]]);
    }
}
