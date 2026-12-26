<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Role;
use App\Support\Access\AccessControl;
use App\Support\Access\Permissions;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Default roles are fixed. A company adds its own, never with more access than the author has. */
final class RoleController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AccessControl $access,
        private readonly Audit $audit,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => Role::query()->orderBy('name')->get()->map(fn (Role $role) => $this->present($role))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $role = Role::create(['key' => 'custom_'.Str::lower(Str::random(12)), 'name' => $data['name']]);
        $this->access->setPermissions($role, $data['permissions']);
        $this->log($request, 'role.created', $role, null, $data);

        return response()->json(['data' => $this->present($role)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $role = $this->editable($request, $id);
        $before = ['name' => $role->name, 'permissions' => $this->access->permissionsForRoles([$role->key])];
        $data = $this->validated($request, $role->id);
        $role->update(['name' => $data['name']]);
        $this->access->setPermissions($role, $data['permissions']);
        $this->log($request, 'role.updated', $role, $before, $data);

        return response()->json(['data' => $this->present($role)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $role = $this->editable($request, $id);
        $organisation = $this->context->organisationId();

        $assigned = DB::table('membership_roles')->where('organisation_id', $organisation)->where('role_id', $role->id)->exists();
        $invited = DB::table('invitations')->where('organisation_id', $organisation)
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())
            ->whereJsonContains('roles', $role->key)->exists();
        abort_if($assigned || $invited, 409, 'This role is still in use.');

        $this->access->setPermissions($role, []);
        $before = ['name' => $role->name];
        $role->delete();
        $this->log($request, 'role.deleted', $role, $before, null);

        return response()->json(null, 204);
    }

    private function editable(Request $request, string $id): Role
    {
        $role = Role::query()->lockForUpdate()->findOrFail($id);
        abort_if(array_key_exists($role->key, Permissions::ROLES), 409, 'Default roles cannot be changed.');
        $held = (array) $request->attributes->get('permissions');
        abort_if(array_diff($this->access->permissionsForRoles([$role->key]), $held) !== [], 403);

        return $role;
    }

    /** @return array{name: string, permissions: list<string>} */
    private function validated(Request $request, ?string $ignore = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail) use ($ignore) {
                $taken = Role::query()->whereRaw('lower(name) = ?', [mb_strtolower((string) $value)])
                    ->when($ignore, fn ($query) => $query->where('id', '!=', $ignore))->exists();
                if ($taken) {
                    $fail('A role with this name already exists.');
                }
            }],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(Permissions::all())],
        ]);

        /** @var list<string> $permissions */
        $permissions = array_values($data['permissions']);
        foreach (Permissions::IMPLIES as $permission => $implied) {
            if (in_array($permission, $permissions, true)) {
                $permissions = array_values(array_unique([...$permissions, ...$implied]));
            }
        }
        abort_if(array_diff($permissions, (array) $request->attributes->get('permissions')) !== [], 403);

        return ['name' => $data['name'], 'permissions' => $permissions];
    }

    /** @return array<string, mixed> */
    private function present(Role $role): array
    {
        return [
            'id' => $role->id,
            'key' => $role->key,
            'name' => $role->name,
            'custom' => ! array_key_exists($role->key, Permissions::ROLES),
            'permissions' => $this->access->permissionsForRoles([$role->key]),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(Request $request, string $action, Role $role, ?array $before, ?array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'role', $role->id, $before, $after);
    }
}
