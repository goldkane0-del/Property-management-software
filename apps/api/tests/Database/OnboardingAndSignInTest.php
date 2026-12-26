<?php

use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->withHeader('Origin', 'http://localhost:5173');
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id];
});

function actionsLogged(object $test): array
{
    return array_column($test->getJson('/api/v1/activity-logs', $test->headers)->assertOk()->json('data'), 'action');
}

it('sets up a company once, creating what was entered', function () {
    $this->actingAs($this->owner);
    $this->getJson('/api/v1/organisation', $this->headers)->assertJsonPath('data.onboarded', false);
    $body = ['legal_entity' => ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'], 'branch_name' => 'Ikeja'];

    $this->postJson('/api/v1/organisation/onboarding', $body, $this->headers)->assertNoContent();

    $this->getJson('/api/v1/organisation', $this->headers)->assertJsonPath('data.onboarded', true);
    $this->getJson('/api/v1/branches', $this->headers)->assertJsonPath('total', 1);
    $this->getJson('/api/v1/legal-entities', $this->headers)->assertJsonPath('total', 1);
    $this->postJson('/api/v1/organisation/onboarding', $body, $this->headers)->assertStatus(409);
});

it('can be skipped, and rejects a half-filled legal entity without creating anything', function () {
    $this->actingAs($this->owner);

    $this->postJson('/api/v1/organisation/onboarding',
        ['legal_entity' => ['name' => 'Ada Ltd'], 'branch_name' => 'Ikeja'], $this->headers)->assertStatus(422);
    $this->getJson('/api/v1/branches', $this->headers)->assertJsonPath('total', 0);

    $this->postJson('/api/v1/organisation/onboarding', ['legal_entity' => null, 'branch_name' => null], $this->headers)
        ->assertNoContent();
});

it('records one sign-in per session in the company, and the sign-out', function () {
    $login = ['email' => 'ada@example.test', 'password' => 'correct horse battery'];
    $this->postJson('/api/v1/auth/login', $login)->assertNoContent();
    $this->getJson('/api/v1/organisation', $this->headers)->assertOk();
    $this->getJson('/api/v1/organisation', $this->headers)->assertOk();
    $this->postJson('/api/v1/auth/logout')->assertNoContent();
    auth()->forgetGuards();
    $this->postJson('/api/v1/auth/login', $login)->assertNoContent();

    $counts = array_count_values(actionsLogged($this));

    expect($counts['auth.signed_in'])->toBe(2)->and($counts['auth.signed_out'])->toBe(1);
});
