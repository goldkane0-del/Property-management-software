<?php

use App\Models\Branch;
use App\Models\Membership;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Access\AccessControl;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Database\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
});

function account(string $name): User
{
    return User::create(['name' => $name, 'email' => "{$name}@example.test", 'password' => 'correct horse battery']);
}

/** @return array{User, Organisation} */
function company(string $name): array
{
    $owner = account($name);

    return [$owner, app(OrganisationProvisioner::class)->create("{$name} Ltd", $owner->id)];
}

function member(Organisation $organisation, string $name, string $role): array
{
    $user = account($name);
    $membership = app(TenantContext::class)->run($organisation->id, function () use ($user, $role) {
        $membership = Membership::create(['user_id' => $user->id, 'status' => 'active']);
        app(AccessControl::class)->setRoles($membership, [$role]);

        return $membership;
    });

    return [$user, $membership];
}

function in_company(Organisation $organisation): array
{
    return ['X-Organisation-Id' => $organisation->id];
}

it('registers a person with their company and signs them in', function () {
    $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/v1/auth/register', [
        'name' => 'Ada', 'email' => 'Ada@Example.test', 'organisation_name' => 'Ada Homes',
        'password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery',
    ])->assertCreated()->assertJsonPath('data.email', 'ada@example.test');

    $this->assertAuthenticated('web');
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.organisations.0.name', 'Ada Homes');
});

it('leaves nothing behind when registration is invalid', function () {
    $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/v1/auth/register', [
        'name' => 'Ada', 'email' => 'ada@example.test', 'organisation_name' => 'Ada Homes',
        'password' => 'short', 'password_confirmation' => 'short',
    ])->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);

    expect(User::query()->count())->toBe(0);
});

it('signs in with the right password only', function () {
    account('ada');
    $this->withHeader('Origin', 'http://localhost:5173');

    $this->postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'wrong'])->assertStatus(422);
    $this->assertGuest('web');
    $this->postJson('/api/v1/auth/login', ['email' => 'ADA@example.test', 'password' => 'correct horse battery'])->assertNoContent();
    $this->assertAuthenticated('web');
});

it('requires sign-in', fn () => $this->getJson('/api/v1/me')->assertUnauthorized());

it('lists only your own organisations and lets you switch between them', function () {
    [$ada, $first] = company('ada');
    [, $other] = company('bola');
    $second = app(OrganisationProvisioner::class)->create('Ada Two', $ada->id);
    $this->actingAs($ada);

    $ids = $this->getJson('/api/v1/me')->assertOk()->json('data.organisations.*.id');

    expect($ids)->toEqualCanonicalizing([$first->id, $second->id]);
    $this->getJson('/api/v1/organisation', in_company($second))->assertOk()->assertJsonPath('data.name', 'Ada Two');
    $this->getJson('/api/v1/organisation', in_company($other))->assertNotFound();
});

it('keeps one company away from another company\'s records', function () {
    [$ada, $adas] = company('ada');
    [$bola, $bolas] = company('bola');
    $branch = app(TenantContext::class)->run($bolas->id, fn () => Branch::create(['name' => 'Ikeja']));
    $this->actingAs($ada);

    $this->getJson('/api/v1/branches', in_company($adas))->assertOk()->assertJsonPath('total', 0);
    $this->patchJson("/api/v1/branches/{$branch->id}", ['name' => 'Mine'], in_company($adas))->assertNotFound();
    $this->deleteJson("/api/v1/branches/{$branch->id}", [], in_company($adas))->assertNotFound();
    $this->getJson('/api/v1/branches', in_company($bolas))->assertNotFound();
    $this->getJson('/api/v1/staff', in_company($adas))->assertOk()->assertJsonPath('total', 1);

    $this->actingAs($bola)->getJson('/api/v1/branches', in_company($bolas))->assertJsonPath('data.0.name', 'Ikeja');
});

it('hides tenant models when no organisation is chosen', function () {
    company('ada');

    expect(Membership::query()->count())->toBe(0)
        ->and(DB::table('memberships')->count())->toBe(0)
        ->and(DB::table('organisations')->count())->toBe(0);
});

it('applies the permission of each role', function (string $role, bool $manages) {
    [, $organisation] = company('ada');
    [$user] = member($organisation, 'staff', $role);
    $this->actingAs($user);
    $expected = $manages ? 200 : 403;

    $this->getJson('/api/v1/branches', in_company($organisation))->assertOk();
    $this->getJson('/api/v1/staff', in_company($organisation))->assertStatus($expected);
    $this->getJson('/api/v1/activity-logs', in_company($organisation))->assertStatus($expected);
    $this->patchJson('/api/v1/organisation', ['name' => 'Renamed'], in_company($organisation))->assertStatus($expected);
    $this->postJson('/api/v1/branches', ['name' => 'Yaba'], in_company($organisation))->assertStatus($manages ? 201 : 403);
})->with([
    ['company_admin', true], ['property_manager', false], ['portfolio_manager', false],
    ['accountant', false], ['leasing_agent', false], ['maintenance_staff', false],
]);

it('lets only an owner grant ownership and never loses the last owner', function () {
    [$owner, $organisation] = company('ada');
    [$admin, $adminMembership] = member($organisation, 'admin', 'company_admin');
    $this->actingAs($admin)
        ->putJson("/api/v1/staff/{$adminMembership->id}/roles", ['roles' => ['company_owner']], in_company($organisation))
        ->assertForbidden();

    $this->actingAs($owner);
    $ownerMembership = collect($this->getJson('/api/v1/staff', in_company($organisation))->json('data'))
        ->firstWhere('email', $owner->email)['id'];
    $this->putJson("/api/v1/staff/{$ownerMembership}/status", ['status' => 'suspended'], in_company($organisation))
        ->assertStatus(409);
    $this->getJson('/api/v1/organisation', in_company($organisation))->assertOk();
});

it('cuts off a suspended member', function () {
    [$owner, $organisation] = company('ada');
    [$user, $membership] = member($organisation, 'staff', 'leasing_agent');

    $this->actingAs($owner)
        ->putJson("/api/v1/staff/{$membership->id}/status", ['status' => 'suspended'], in_company($organisation))
        ->assertOk();

    $this->actingAs($user)->getJson('/api/v1/branches', in_company($organisation))->assertNotFound();
});

it('records changes in a log the application cannot alter', function () {
    [$owner, $organisation] = company('ada');
    $this->actingAs($owner)->postJson('/api/v1/branches', ['name' => 'Yaba'], in_company($organisation))->assertCreated();

    $this->getJson('/api/v1/activity-logs', in_company($organisation))
        ->assertOk()->assertJsonPath('data.0.action', 'branch.created');

    expect(fn () => app(TenantContext::class)->run($organisation->id, fn () => DB::table('audit_logs')->delete()))
        ->toThrow(QueryException::class, 'permission denied');
});

it('validates the accounting currency of a legal entity', function () {
    [$owner, $organisation] = company('ada');
    $this->actingAs($owner);

    $this->postJson('/api/v1/legal-entities', ['name' => 'A', 'country' => 'NG', 'base_currency' => 'ZZZ'], in_company($organisation))
        ->assertStatus(422);
    $this->postJson('/api/v1/legal-entities', ['name' => 'A', 'country' => 'NG', 'base_currency' => 'NGN'], in_company($organisation))
        ->assertCreated();
});
