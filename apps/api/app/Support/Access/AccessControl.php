<?php

namespace App\Support\Access;

use App\Models\Membership;
use App\Models\Role;
use App\Support\Database\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Roles and permissions. Every method runs inside an organisation context. */
final class AccessControl
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * Default roles take their permissions from code, so a permission added by a later stage
     * reaches existing companies. Only custom roles store theirs.
     */
    public function provisionRoles(): void
    {
        foreach (Permissions::ROLES as $key => [$name]) {
            Role::create(['key' => $key, 'name' => $name]);
        }
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    public function permissionsForRoles(array $keys): array
    {
        $permissions = [];
        foreach ($keys as $key) {
            $permissions = [...$permissions, ...(Permissions::ROLES[$key][1] ?? [])];
        }

        /** @var list<string> $custom */
        $custom = DB::table('role_permissions as rp')
            ->join('roles as r', 'r.id', '=', 'rp.role_id')
            ->where('rp.organisation_id', $this->organisation())
            ->whereIn('r.key', array_diff($keys, array_keys(Permissions::ROLES)))
            ->pluck('rp.permission')
            ->all();

        return array_values(array_unique([...$permissions, ...$custom]));
    }

    /** @param list<string> $permissions */
    public function setPermissions(Role $role, array $permissions): void
    {
        DB::table('role_permissions')
            ->where('organisation_id', $this->organisation())->where('role_id', $role->id)->delete();

        foreach ($permissions as $permission) {
            DB::table('role_permissions')->insert($this->row(['role_id' => $role->id, 'permission' => $permission]));
        }
    }

    /** @param list<string> $keys */
    public function setRoles(Membership $membership, array $keys): void
    {
        DB::table('membership_roles')
            ->where('organisation_id', $this->organisation())
            ->where('membership_id', $membership->id)
            ->delete();

        foreach (Role::query()->whereIn('key', $keys)->get() as $role) {
            DB::table('membership_roles')->insert($this->row(['membership_id' => $membership->id, 'role_id' => $role->id]));
        }
    }

    /** @return list<string> */
    public function rolesOf(string $membershipId): array
    {
        /** @var list<string> */
        return DB::table('membership_roles as mr')
            ->join('roles as r', 'r.id', '=', 'mr.role_id')
            ->where('mr.organisation_id', $this->organisation())
            ->where('mr.membership_id', $membershipId)
            ->orderBy('r.key')
            ->pluck('r.key')
            ->all();
    }

    /** @return list<string> */
    public function permissionsOf(string $membershipId): array
    {
        return $this->permissionsForRoles($this->rolesOf($membershipId));
    }

    public function activeOwnerCount(): int
    {
        return DB::table('memberships as m')
            ->join('membership_roles as mr', 'mr.membership_id', '=', 'm.id')
            ->join('roles as r', 'r.id', '=', 'mr.role_id')
            ->where('m.organisation_id', $this->organisation())
            ->where('m.status', 'active')
            ->where('r.key', Permissions::OWNER_ROLE)
            ->count();
    }

    private function organisation(): string
    {
        return $this->context->organisationId() ?? throw new LogicException('No organisation context.');
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    private function row(array $values): array
    {
        return $values + [
            'id' => (string) Str::uuid7(),
            'organisation_id' => $this->organisation(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
