<?php

use App\Models\Membership;
use App\Models\User;
use App\Support\Access\AccessControl;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Database\TenantContext;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id];
    $this->actingAs($this->owner);
    $this->entity = $this->postJson('/api/v1/legal-entities',
        ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'], $this->headers)->json('data.id');
});

function propertyBody(object $test, string $name, string $type = 'apartment'): array
{
    return ['legal_entity_id' => $test->entity, 'name' => $name, 'type' => $type, 'branch_id' => null,
        'address_line' => '1 Allen Avenue', 'city' => 'Ikeja', 'region' => null, 'country' => 'NG',
        'postal_code' => null, 'description' => null];
}

function unitBody(string $number, array $with = []): array
{
    return $with + ['number' => $number, 'type' => 'flat', 'building_id' => null, 'size' => null,
        'size_unit' => null, 'bedrooms' => 2, 'status' => 'vacant'];
}

function property(object $test, string $name, string $type = 'apartment'): string
{
    return $test->postJson('/api/v1/properties', propertyBody($test, $name, $type), $test->headers)
        ->assertCreated()->json('data.id');
}

/** Adds a member with one role and returns the user and membership ID. */
function staffMember(object $test, string $role): array
{
    $user = User::create(['name' => $role, 'email' => "{$role}@example.test", 'password' => 'correct horse battery']);
    $id = app(TenantContext::class)->run($test->organisation->id, function () use ($user, $role) {
        $membership = Membership::create(['user_id' => $user->id, 'status' => 'active']);
        app(AccessControl::class)->setRoles($membership, [$role]);

        return $membership->id;
    });

    return [$user, $id];
}

it('takes the currency from the legal entity and gives a single-family home its unit', function () {
    $id = property($this, 'Palm House', 'single_family');

    $this->getJson("/api/v1/properties/{$id}", $this->headers)
        ->assertJsonPath('data.currency', 'NGN')->assertJsonPath('data.units.0.number', '1');
});

it('keeps unit numbers unique in a property and buildings inside it', function () {
    $first = property($this, 'One Court');
    $second = property($this, 'Two Court');
    $building = $this->postJson("/api/v1/properties/{$second}/buildings", ['name' => 'Block A'], $this->headers)->json('data.id');

    $this->postJson("/api/v1/properties/{$first}/units", unitBody('1'), $this->headers)->assertCreated();
    $this->postJson("/api/v1/properties/{$first}/units", unitBody('1'), $this->headers)->assertStatus(422);
    $this->postJson("/api/v1/properties/{$first}/units", unitBody('2', ['building_id' => $building]), $this->headers)->assertStatus(422);
    $this->postJson("/api/v1/properties/{$second}/units", unitBody('1', ['building_id' => $building]), $this->headers)->assertCreated();
    $this->deleteJson("/api/v1/buildings/{$building}", [], $this->headers)->assertStatus(409);
});

it('counts occupancy, keeps unit history and deletes only empty properties', function () {
    $id = property($this, 'One Court');
    $unit = $this->postJson("/api/v1/properties/{$id}/units", unitBody('1'), $this->headers)->json('data.id');
    $this->patchJson("/api/v1/units/{$unit}", unitBody('1', ['status' => 'occupied']), $this->headers)->assertOk();

    $this->getJson('/api/v1/properties/summary', $this->headers)->assertJsonPath('data.occupied', 1);
    $this->getJson("/api/v1/units/{$unit}/history", $this->headers)->assertJsonCount(2, 'data');
    $this->deleteJson("/api/v1/properties/{$id}", [], $this->headers)->assertStatus(409);
    $this->deleteJson('/api/v1/properties/'.property($this, 'Empty Plot'), [], $this->headers)->assertNoContent();
    $this->postJson("/api/v1/properties/{$id}/archive", [], $this->headers)->assertNoContent();
    $this->postJson("/api/v1/properties/{$id}/units", unitBody('2'), $this->headers)->assertStatus(409);
});

it('shows property staff only what is assigned to them', function (string $role, bool $throughPortfolio) {
    $mine = property($this, 'Mine');
    $other = property($this, 'Other');
    $unit = $this->postJson("/api/v1/properties/{$other}/units", unitBody('1'), $this->headers)->json('data.id');
    [$user, $member] = staffMember($this, $role);
    $scopes = ['property_ids' => [$mine], 'portfolio_ids' => []];
    if ($throughPortfolio) {
        $portfolio = $this->postJson('/api/v1/portfolios', ['name' => 'North'], $this->headers)->json('data.id');
        $this->putJson("/api/v1/portfolios/{$portfolio}/properties", ['property_ids' => [$mine]], $this->headers)->assertOk();
        $scopes = ['property_ids' => [], 'portfolio_ids' => [$portfolio]];
    }
    $this->putJson("/api/v1/staff/{$member}/scopes", $scopes, $this->headers)->assertNoContent();
    $this->actingAs($user);

    $this->getJson('/api/v1/properties', $this->headers)->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $mine);
    $this->getJson("/api/v1/properties/{$other}", $this->headers)->assertNotFound();
    $this->getJson("/api/v1/units/{$unit}/history", $this->headers)->assertNotFound();
    $this->patchJson("/api/v1/units/{$unit}", unitBody('1'), $this->headers)->assertStatus($role === 'leasing_agent' ? 403 : 404);
    $this->postJson('/api/v1/properties', propertyBody($this, 'New'), $this->headers)->assertForbidden();
})->with([['property_manager', false], ['portfolio_manager', true], ['leasing_agent', false]]);

it('keeps properties inside their company', function () {
    $id = property($this, 'Mine');
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);
    $headers = ['X-Organisation-Id' => $other->id];
    $this->actingAs($bola);

    $this->getJson("/api/v1/properties/{$id}", $headers)->assertNotFound();
    $this->postJson('/api/v1/properties', propertyBody($this, 'Theirs'), $headers)->assertStatus(422);
    $portfolio = $this->postJson('/api/v1/portfolios', ['name' => 'P'], $headers)->json('data.id');
    $this->putJson("/api/v1/portfolios/{$portfolio}/properties", ['property_ids' => [$id]], $headers)->assertStatus(422);
});
