<?php

use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id, 'Accept' => 'application/json'];
    $this->actingAs($this->owner);
    $entity = $this->postJson('/api/v1/legal-entities',
        ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'], $this->headers)->json('data.id');
    $this->property = $this->postJson('/api/v1/properties', ['legal_entity_id' => $entity, 'name' => 'House',
        'type' => 'single_family', 'branch_id' => null, 'address_line' => '1 Road', 'city' => 'Ikeja', 'region' => null,
        'country' => 'NG', 'postal_code' => null, 'description' => null], $this->headers)->json('data.id');
    $this->unit = $this->getJson("/api/v1/properties/{$this->property}", $this->headers)->json('data.units.0.id');
});

function person(string $name): array
{
    return ['kind' => 'individual', 'name' => $name, 'email' => null, 'phone' => null, 'address' => null];
}

function add(string $role, string $name): string
{
    return test()->postJson("/api/v1/{$role}", person($name), test()->headers)->assertCreated()->json('data.id');
}

function share(string $owner, string $share, string $from, ?string $to = null)
{
    return test()->postJson('/api/v1/properties/'.test()->property.'/ownerships',
        ['owner_id' => $owner, 'share' => $share, 'starts_on' => $from, 'ends_on' => $to], test()->headers);
}

function applicationFor(string $tenant): array
{
    return ['tenant_id' => $tenant, 'unit_id' => test()->unit, 'desired_start' => null,
        'monthly_income' => '350000', 'employer' => null, 'message' => null];
}

it('never lets shares pass the whole property on any day', function () {
    [$one, $two] = [add('owners', 'One'), add('owners', 'Two')];
    share($one, '60', '2027-01-01', '2027-06-30')->assertCreated();
    share($two, '40', '2027-01-01')->assertCreated();
    $three = add('owners', 'Three');

    share($three, '0.01', '2027-03-01')->assertStatus(422)->assertJsonValidationErrors('share');
    share($three, '60.01', '2027-07-01')->assertStatus(422);
    share($three, '60', '2027-07-01')->assertCreated();
    // A later period fills the property, so an open-ended share from the past cannot.
    share(add('owners', 'Four'), '1', '2026-01-01')->assertStatus(422);
    share(add('owners', 'Five'), '1', '2026-01-01', '2026-12-31')->assertCreated();
    share($two, '1', '2028-01-01')->assertStatus(422)->assertJsonValidationErrors('owner_id');
});

it('requires a share for an agreement and allows one agreement at a time', function () {
    $owner = add('owners', 'One');
    $url = "/api/v1/properties/{$this->property}/agreements";
    $body = ['owner_id' => $owner, 'starts_on' => '2027-01-01', 'ends_on' => null, 'fee_basis' => 'rent_collected',
        'fee_rate' => '7.5', 'fee_amount' => null, 'reserve_amount' => '50000', 'approval_limit' => null];
    $this->postJson($url, $body, $this->headers)->assertStatus(422)->assertJsonValidationErrors('owner_id');
    share($owner, '100', '2027-01-01')->assertCreated();
    $this->postJson($url, $body, $this->headers)->assertCreated();
    $this->postJson($url, $body, $this->headers)->assertStatus(422)->assertJsonValidationErrors('starts_on');

    $this->getJson("/api/v1/properties/{$this->property}/ownership", $this->headers)
        ->assertJsonPath('data.agreements.0.fee_rate_bps', 750)
        ->assertJsonPath('data.agreements.0.reserve', ['amount' => 5000000, 'currency' => 'NGN']);
});

it('takes an application from submission to a final decision', function () {
    $tenant = add('tenants', 'Tola');
    $id = $this->postJson('/api/v1/applications', applicationFor($tenant), $this->headers)
        ->assertCreated()->assertJsonPath('data.status', 'submitted')->json('data.id');
    $this->postJson('/api/v1/applications', applicationFor($tenant), $this->headers)->assertStatus(422);
    $decide = fn (string $status) => $this->postJson("/api/v1/applications/{$id}/decision",
        ['status' => $status, 'note' => null], $this->headers);
    $decide('under_review')->assertOk();
    $decide('approved')->assertOk();
    $decide('declined')->assertStatus(409);
});

it('runs test screening only with consent, and never as a pass or fail', function () {
    $id = $this->postJson('/api/v1/applications', applicationFor(add('tenants', 'Tola')), $this->headers)->json('data.id');
    $url = "/api/v1/applications/{$id}/screening";
    $this->postJson($url, ['consent' => false], $this->headers)->assertStatus(422);
    $this->postJson($url, ['consent' => true], $this->headers)->assertCreated()
        ->assertJsonPath('data.screening.is_test', true)->assertJsonPath('data.screening.status', 'not_checked');

    app()->detectEnvironment(fn () => 'production');
    $this->postJson($url, ['consent' => true], $this->headers)->assertStatus(503);
});

it('limits a leasing agent to their own tenants and assigned properties', function () {
    $other = add('tenants', 'Not theirs');
    [$agent, $membership] = staffMember($this, 'leasing_agent');
    $this->actingAs($agent);
    $mine = add('tenants', 'Theirs');

    $this->getJson('/api/v1/tenants', $this->headers)->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $mine);
    $this->getJson("/api/v1/tenants/{$other}", $this->headers)->assertNotFound();
    $this->postJson('/api/v1/applications', applicationFor($mine), $this->headers)->assertNotFound();
    $this->getJson('/api/v1/owners', $this->headers)->assertForbidden();

    $this->actingAs($this->owner);
    $this->putJson("/api/v1/staff/{$membership}/scopes",
        ['property_ids' => [$this->property], 'portfolio_ids' => []], $this->headers)->assertSuccessful();
    $this->actingAs($agent);
    $id = $this->postJson('/api/v1/applications', applicationFor($mine), $this->headers)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/applications/{$id}/decision", ['status' => 'approved', 'note' => null], $this->headers)
        ->assertForbidden();
});

it('hides people from other companies', function () {
    $owner = add('owners', 'One');
    $tenant = add('tenants', 'Tola');
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);
    $headers = ['X-Organisation-Id' => $other->id, 'Accept' => 'application/json'];
    $this->actingAs($bola);

    $this->getJson("/api/v1/owners/{$owner}", $headers)->assertNotFound();
    $this->getJson("/api/v1/tenants/{$tenant}", $headers)->assertNotFound();
    $this->getJson("/api/v1/properties/{$this->property}/ownership", $headers)->assertNotFound();
});
