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

    public function provisionRoles(): void
    {
        foreach (Permissions::ROLES as $key => [$name, $permissions]) {
            $role = Role::create(['key' => $key, 'name' => $name]);

            foreach ($permissions as $permission) {
                DB::table('role_permissions')->insert($this->row(['role_id' => $role->id, 'permission' => $permission]));
            }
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
        /** @var list<string> */
        return DB::table('membership_roles as mr')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'mr.role_id')
            ->where('mr.organisation_id', $this->organisation())
            ->where('mr.membership_id', $membershipId)
            ->distinct()
            ->pluck('rp.permission')
            ->all();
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
