<?php

namespace App\Support\Access;

use App\Models\Membership;
use App\Models\Organisation;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Support\Str;

/** Creates a company with its default roles and first owner, all or nothing. */
final class OrganisationProvisioner
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AccessControl $access,
        private readonly Audit $audit,
    ) {}

    public function create(string $name, string $ownerId): Organisation
    {
        $id = (string) Str::uuid7();

        return $this->context->run($id, function () use ($id, $name, $ownerId) {
            $organisation = new Organisation(['name' => $name]);
            $organisation->id = $id;
            $organisation->save();

            $this->access->provisionRoles();
            $membership = Membership::create(['user_id' => $ownerId, 'status' => 'active']);
            $this->access->setRoles($membership, [Permissions::OWNER_ROLE]);
            $this->audit->record($ownerId, 'organisation.created', 'organisation', $id, after: ['name' => $name]);

            return $organisation;
        }, userId: $ownerId);
    }
}
