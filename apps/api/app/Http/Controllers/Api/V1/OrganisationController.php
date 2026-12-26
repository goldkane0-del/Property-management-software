<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Membership;
use App\Models\Organisation;
use App\Models\Role;
use App\Support\Access\AccessControl;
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

    public function show(Request $request, TenantContext $context, AccessControl $access): JsonResponse
    {
        $organisation = Organisation::query()->findOrFail($context->organisationId());
        /** @var Membership $membership */
        $membership = $request->attributes->get('membership');

        return response()->json(['data' => [
            'id' => $organisation->id,
            'name' => $organisation->name,
            'mfa_required' => $request->attributes->get('mfa_required'),
            'onboarded' => $organisation->onboarded_at !== null,
            'permissions' => $request->attributes->get('permissions'),
            'roles' => Role::query()->whereIn('key', $access->rolesOf($membership->id))->orderBy('name')->pluck('name'),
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
