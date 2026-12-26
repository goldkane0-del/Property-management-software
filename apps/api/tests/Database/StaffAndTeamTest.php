<?php

use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id];
    $this->actingAs($this->owner);
    $this->member = $this->getJson('/api/v1/staff', $this->headers)->json('data.0.id');
});

it('stores a staff profile and forgets a branch that is archived', function () {
    $branch = $this->postJson('/api/v1/branches', ['name' => 'Ikeja'], $this->headers)->json('data.id');

    $this->patchJson("/api/v1/staff/{$this->member}",
        ['job_title' => 'Director', 'phone' => '+234 800 000 0000', 'branch_id' => $branch], $this->headers)->assertOk();
    $this->getJson('/api/v1/staff', $this->headers)
        ->assertJsonPath('data.0.job_title', 'Director')->assertJsonPath('data.0.branch_name', 'Ikeja');

    $this->deleteJson("/api/v1/branches/{$branch}", [], $this->headers)->assertNoContent();
    $this->getJson('/api/v1/staff', $this->headers)->assertJsonPath('data.0.branch_id', null);
});

it('creates, changes and deletes a team', function () {
    $team = $this->postJson('/api/v1/teams', ['name' => 'Leasing', 'member_ids' => [$this->member]], $this->headers)
        ->assertCreated()->json('data');
    $this->postJson('/api/v1/teams', ['name' => 'leasing', 'member_ids' => []], $this->headers)->assertStatus(422);

    $this->patchJson("/api/v1/teams/{$team['id']}", ['name' => 'Lettings', 'member_ids' => []], $this->headers)
        ->assertOk()->assertJsonPath('data.member_ids', []);
    $this->deleteJson("/api/v1/teams/{$team['id']}", [], $this->headers)->assertNoContent();
});

it('keeps teams, members and branches inside their company', function () {
    $branch = $this->postJson('/api/v1/branches', ['name' => 'Ikeja'], $this->headers)->json('data.id');
    $team = $this->postJson('/api/v1/teams', ['name' => 'Leasing', 'member_ids' => []], $this->headers)->json('data.id');
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);
    $headers = ['X-Organisation-Id' => $other->id];
    $this->actingAs($bola);
    $own = $this->getJson('/api/v1/staff', $headers)->json('data.0.id');

    $this->getJson('/api/v1/teams', $headers)->assertOk()->assertJsonPath('data', []);
    $this->deleteJson("/api/v1/teams/{$team}", [], $headers)->assertNotFound();
    $this->postJson('/api/v1/teams', ['name' => 'Mine', 'member_ids' => [$this->member]], $headers)->assertStatus(422);
    $this->patchJson("/api/v1/staff/{$own}", ['job_title' => null, 'phone' => null, 'branch_id' => $branch], $headers)
        ->assertStatus(422);
    $this->patchJson("/api/v1/staff/{$this->member}", ['job_title' => 'X', 'phone' => null, 'branch_id' => null], $headers)
        ->assertNotFound();
});
