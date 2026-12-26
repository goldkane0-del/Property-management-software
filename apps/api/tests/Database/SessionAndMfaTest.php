<?php

use App\Models\Membership;
use App\Models\User;
use App\Support\Access\AccessControl;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Database\TenantContext;
use App\Support\Security\Sessions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->withHeader('Origin', 'http://localhost:5173');
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id];
    $this->login = ['email' => 'ada@example.test', 'password' => 'correct horse battery'];
});

it('closes the company to a finance role until two-step sign-in is on', function () {
    config(['security.mfa_roles' => ['company_owner']]);
    $this->actingAs($this->owner);

    $this->getJson('/api/v1/organisation', $this->headers)->assertOk()->assertJsonPath('data.mfa_required', true);
    $this->getJson('/api/v1/staff', $this->headers)->assertForbidden();
    $this->postJson('/api/v1/branches', ['name' => 'Ikeja'], $this->headers)->assertForbidden();

    $this->owner->forceFill(['two_factor_confirmed_at' => now()])->save();

    $this->getJson('/api/v1/organisation', $this->headers)->assertJsonPath('data.mfa_required', false);
    $this->getJson('/api/v1/staff', $this->headers)->assertOk();
});

it('keeps this session and rejects older ones after signing out the others', function () {
    $this->postJson('/api/v1/auth/login', $this->login)->assertNoContent();
    $this->travel(1)->seconds();

    $this->postJson('/api/v1/auth/sessions/revoke')->assertNoContent();
    $this->getJson('/api/v1/me')->assertOk();

    $this->travel(1)->seconds();
    $this->owner->forceFill(['sessions_revoked_at' => Sessions::now()])->save();
    auth()->forgetGuards();
    $this->getJson('/api/v1/me')->assertUnauthorized();
});

it('lets a manager end a member\'s sessions for the company', function () {
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $member = app(TenantContext::class)->run($this->organisation->id, function () use ($bola) {
        $membership = Membership::create(['user_id' => $bola->id, 'status' => 'active']);
        app(AccessControl::class)->setRoles($membership, ['leasing_agent']);

        return $membership->id;
    });

    $this->postJson('/api/v1/auth/login', ['email' => 'bola@example.test', 'password' => 'correct horse battery'])->assertNoContent();
    $this->getJson('/api/v1/organisation', $this->headers)->assertOk();
    $this->travel(1)->seconds();

    $this->actingAs($this->owner)->postJson("/api/v1/staff/{$member}/sign-out", [], $this->headers)->assertNoContent();

    $this->actingAs($bola)->getJson('/api/v1/organisation', $this->headers)->assertUnauthorized();
    $this->travel(1)->seconds();
    auth()->forgetGuards();
    $this->postJson('/api/v1/auth/login', ['email' => 'bola@example.test', 'password' => 'correct horse battery'])->assertNoContent();
    $this->getJson('/api/v1/organisation', $this->headers)->assertOk();
});
