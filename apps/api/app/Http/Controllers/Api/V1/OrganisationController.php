<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Organisation;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OrganisationController
{
    public function store(Request $request, OrganisationProvisioner $provisioner): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $organisation = $provisioner->create($data['name'], (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => ['id' => $organisation->id, 'name' => $organisation->name]], 201);
    }

    public function show(Request $request, TenantContext $context): JsonResponse
    {
        $organisation = Organisation::query()->findOrFail($context->organisationId());

        return response()->json(['data' => [
            'id' => $organisation->id,
            'name' => $organisation->name,
            'permissions' => $request->attributes->get('permissions'),
        ]]);
    }

    public function update(Request $request, TenantContext $context, Audit $audit): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $organisation = Organisation::query()->lockForUpdate()->findOrFail($context->organisationId());
        $before = ['name' => $organisation->name];
        $organisation->update($data);
        $audit->record((string) $request->user()?->getAuthIdentifier(), 'organisation.updated', 'organisation', $organisation->id, $before, $data);

        return response()->json(['data' => ['id' => $organisation->id, 'name' => $organisation->name]]);
    }
}
