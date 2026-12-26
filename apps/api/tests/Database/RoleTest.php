<?php

use App\Models\Membership;
use App\Models\User;
use App\Support\Access\AccessControl;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Database\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    Mail::fake();
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->owner->forceFill(['email_verified_at' => now()])->save();
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id];
});

/** Adds a member with the given role and returns the user and membership ID. */
function joins(object $test, string $name, string $role): array
{
    $user = User::create(['name' => $name, 'email' => "{$name}@example.test", 'password' => 'correct horse battery']);
    $id = app(TenantContext::class)->run($test->organisation->id, function () use ($user, $role) {
        $membership = Membership::create(['user_id' => $user->id, 'status' => 'active']);
        app(AccessControl::class)->setRoles($membership, [$role]);

        return $membership->id;
    });

    return [$user, $id];
}

function makeRole(object $test, string $name, array $permissions): array
{
    return $test->actingAs($test->owner)
        ->postJson('/api/v1/roles', ['name' => $name, 'permissions' => $permissions], $test->headers)
        ->assertCreated()->json('data');
}

it('grants exactly what a custom role lists, plus what it implies', function () {
    $role = makeRole($this, 'Coordinator', ['team.manage']);
    expect($role['permissions'])->toEqualCanonicalizing(['team.manage', 'team.view']);
    [$user] = joins($this, 'coordinator', $role['key']);

    $this->actingAs($user)->getJson('/api/v1/staff', $this->headers)->assertOk();
    $this->getJson('/api/v1/activity-logs', $this->headers)->assertForbidden();
});

it('does not let a limited manager give or take more access than they hold', function () {
    $role = makeRole($this, 'Coordinator', ['team.manage', 'roles.manage']);
    [$user, $ownId] = joins($this, 'coordinator', $role['key']);
    [, $adminId] = joins($this, 'admin', 'company_admin');
    $this->actingAs($user);

    $this->putJson("/api/v1/staff/{$ownId}/roles", ['roles' => ['company_admin']], $this->headers)->assertForbidden();
    $this->putJson("/api/v1/staff/{$adminId}/status", ['status' => 'suspended'], $this->headers)->assertForbidden();
    $this->postJson('/api/v1/roles', ['name' => 'Sneaky', 'permissions' => ['audit.view']], $this->headers)->assertForbidden();
    $this->patchJson("/api/v1/roles/{$role['id']}", ['name' => 'Coordinator', 'permissions' => ['audit.view']], $this->headers)
        ->assertForbidden();
});

it('protects default roles and roles in use', function () {
    $default = collect($this->actingAs($this->owner)->getJson('/api/v1/roles', $this->headers)->json('data'))
        ->firstWhere('key', 'accountant')['id'];
    $this->deleteJson("/api/v1/roles/{$default}", [], $this->headers)->assertStatus(409);

    $role = makeRole($this, 'Viewer', ['team.view']);
    $this->postJson('/api/v1/roles', ['name' => 'viewer', 'permissions' => []], $this->headers)->assertStatus(422);
    $this->postJson('/api/v1/invitations', ['email' => 'new@example.test', 'roles' => [$role['key']]], $this->headers)->assertCreated();
    $this->deleteJson("/api/v1/roles/{$role['id']}", [], $this->headers)->assertStatus(409);

    $unused = makeRole($this, 'Spare', []);
    $this->deleteJson("/api/v1/roles/{$unused['id']}", [], $this->headers)->assertNoContent();
});

it('keeps custom roles inside their company', function () {
    $role = makeRole($this, 'Coordinator', ['team.view']);
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);
    $headers = ['X-Organisation-Id' => $other->id];
    $this->actingAs($bola);

    $this->deleteJson("/api/v1/roles/{$role['id']}", [], $headers)->assertNotFound();
    $membership = $this->getJson('/api/v1/staff', $headers)->json('data.0.id');
    $this->putJson("/api/v1/staff/{$membership}/roles", ['roles' => [$role['key']]], $headers)->assertStatus(422);
});

it('keeps a legal entity\'s base currency when it is edited', function () {
    $id = $this->actingAs($this->owner)
        ->postJson('/api/v1/legal-entities', ['name' => 'A', 'country' => 'NG', 'base_currency' => 'NGN'], $this->headers)
        ->json('data.id');

    $this->patchJson("/api/v1/legal-entities/{$id}", ['name' => 'B', 'country' => 'GH', 'base_currency' => 'USD'], $this->headers)
        ->assertOk()->assertJsonPath('data.name', 'B')->assertJsonPath('data.base_currency', 'NGN');
});
