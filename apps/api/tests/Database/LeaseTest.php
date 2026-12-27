<?php

use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Leasing\Schedule;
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
    $this->tenant = $this->postJson('/api/v1/tenants',
        ['kind' => 'individual', 'name' => 'Tola', 'email' => null, 'phone' => null, 'address' => null], $this->headers)->json('data.id');
});

function terms(string $from, ?string $to): array
{
    return ['unit_id' => test()->unit, 'application_id' => null, 'type' => 'residential_fixed', 'starts_on' => $from,
        'ends_on' => $to, 'rent_amount' => '100000', 'frequency' => 'monthly', 'deposit_amount' => '200000',
        'deposit_holder' => 'manager', 'late_fee_type' => 'percent', 'late_fee' => '5', 'grace_days' => 7,
        'tenant_ids' => [test()->tenant], 'charges' => [['name' => 'Service', 'amount' => '5000']]];
}

function draft(string $from, ?string $to): string
{
    return test()->postJson('/api/v1/leases', terms($from, $to), test()->headers)->assertCreated()->json('data.id');
}

function step(string $id, string $step, array $body = [])
{
    return test()->postJson("/api/v1/leases/{$id}/{$step}", $body, test()->headers);
}

it('runs a whole lease life and keeps occupancy in step', function () {
    $start = now()->subMonths(2)->toDateString();
    $end = now()->addMonths(2)->toDateString();
    $id = draft($start, $end);
    $unit = fn () => $this->getJson("/api/v1/properties/{$this->property}", $this->headers)->json('data.units.0.occupancy');
    expect($unit())->toBe('vacant');

    step($id, 'activate')->assertOk()->assertJsonPath('data.state', 'active');
    expect($unit())->toBe('occupied');
    $this->getJson('/api/v1/properties/summary', $this->headers)->assertJsonPath('data.occupied', 1)->assertJsonPath('data.vacant', 0);
    $this->deleteJson("/api/v1/units/{$this->unit}", [], $this->headers)->assertStatus(409);

    step($id, 'amend', ['effective_on' => now()->toDateString(), 'rent_amount' => '120000', 'ends_on' => null, 'note' => 'Review'])->assertOk();
    $renewal = step($id, 'renew', ['ends_on' => null, 'rent_amount' => '130000'])->assertCreated()->json('data.id');
    step($id, 'renew', ['ends_on' => null, 'rent_amount' => '130000'])->assertStatus(409);
    step($renewal, 'activate')->assertOk()->assertJsonPath('data.state', 'upcoming');

    step($id, 'terminate', ['terminated_on' => now()->subDay()->toDateString(), 'reason' => 'Agreed'])
        ->assertOk()->assertJsonPath('data.state', 'terminated');
    expect($unit())->toBe('vacant');
});

it('never lets two leases cover the same day', function () {
    step(draft('2027-01-01', '2027-12-31'), 'activate')->assertOk();
    step(draft('2027-12-31', null), 'activate')->assertStatus(422);
    step(draft('2028-01-01', null), 'activate')->assertOk();
    step(draft('2029-01-01', '2029-02-01'), 'activate')->assertStatus(422);
});

it('allows only drafts to be rewritten or deleted', function () {
    $id = draft('2027-01-01', null);
    $this->patchJson("/api/v1/leases/{$id}", terms('2027-02-01', null), $this->headers)->assertOk();
    step($id, 'activate')->assertOk();
    $this->patchJson("/api/v1/leases/{$id}", terms('2027-03-01', null), $this->headers)->assertStatus(409);
    $this->deleteJson("/api/v1/leases/{$id}", [], $this->headers)->assertStatus(409);
});

it('applies a new rent from the next period and prorates the last one', function () {
    $rows = Schedule::build('2027-01-01', '2027-12-31', '2027-03-10', 'monthly', 3100, 310, ['2027-02-01' => 6200]);

    expect(array_column($rows, 'rent'))->toBe([3100, 6200, 2000])
        ->and(array_column($rows, 'charges'))->toBe([310, 310, 100])
        ->and($rows[2]['period_end'])->toBe('2027-03-10');
});

it('keeps month-end starts on the month end', function () {
    $rows = Schedule::build('2027-01-31', '2027-04-29', null, 'monthly', 100, 0);

    expect(array_column($rows, 'due_on'))->toBe(['2027-01-31', '2027-02-28', '2027-03-31']);
});

it('asks for a signature only in test mode and never claims one', function () {
    $id = draft('2027-01-01', null);
    step($id, 'signature-requests')->assertCreated();
    $this->getJson("/api/v1/leases/{$id}", $this->headers)
        ->assertJsonPath('data.signature.is_test', true)->assertJsonPath('data.signature.status', 'not_sent');
});

it('lets a leasing agent draft but not activate, and only where assigned', function () {
    $id = draft('2027-01-01', null);
    [$agent, $membership] = staffMember($this, 'leasing_agent');
    $this->actingAs($agent);
    $this->getJson("/api/v1/leases/{$id}", $this->headers)->assertNotFound();
    $this->actingAs($this->owner);
    $this->putJson("/api/v1/staff/{$membership}/scopes",
        ['property_ids' => [$this->property], 'portfolio_ids' => []], $this->headers)->assertSuccessful();
    $this->actingAs($agent);
    $this->getJson("/api/v1/leases/{$id}", $this->headers)->assertOk();
    step($id, 'activate')->assertForbidden();
});

it('hides leases from other companies', function () {
    $id = draft('2027-01-01', null);
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);
    $this->actingAs($bola);

    $this->getJson("/api/v1/leases/{$id}", ['X-Organisation-Id' => $other->id, 'Accept' => 'application/json'])->assertNotFound();
});
