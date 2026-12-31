<?php

use App\Mail\TeamInvitation;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\QueuedResetPassword;
use App\Support\Access\OrganisationProvisioner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations, password_reset_tokens cascade');
    Mail::fake();
    $this->withHeader('Origin', 'http://localhost:5173');

    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->owner->forceFill(['email_verified_at' => now()])->save();
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id];
});

/** Ends the test session, so the next request does not inherit the last user. */
function signOut(): void
{
    auth('web')->logout();
    app('auth')->forgetGuards();
    session()->flush();
}

/** Sends an invitation as the owner and returns the token from the queued email. */
function inviteAndReadToken(object $test, string $email = 'new@example.test'): string
{
    $test->actingAs($test->owner)
        ->postJson('/api/v1/invitations', ['email' => $email, 'roles' => ['accountant']], $test->headers)
        ->assertCreated();

    $url = '';
    Mail::assertQueued(TeamInvitation::class, function (TeamInvitation $mail) use (&$url, $email) {
        if ($mail->hasTo($email)) {
            $url = $mail->url;
        }

        return true;
    });
    signOut();

    return explode('#', $url)[1];
}

function newAccount(string $token): array
{
    return ['token' => $token, 'name' => 'New Person', 'password' => 'another long password', 'password_confirmation' => 'another long password'];
}

it('lets an invited person create an account and join once', function () {
    $token = inviteAndReadToken($this);

    $this->postJson('/api/v1/invitations/preview', ['token' => $token])
        ->assertOk()->assertJsonPath('data.organisation', 'Ada Homes')->assertJsonPath('data.has_account', false);
    $this->postJson('/api/v1/invitations/accept', newAccount($token))->assertNoContent();
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.organisations.0.name', 'Ada Homes');
    $this->getJson('/api/v1/organisation', $this->headers)->assertOk()->assertJsonPath('data.permissions', ['legal_entities.view', 'properties.view', 'properties.all', 'portfolios.view', 'documents.view', 'documents.manage', 'valuations.view', 'owners.view', 'owners.manage', 'tenants.view', 'applications.view', 'leases.view', 'ledger.view', 'ledger.manage', 'invoices.view', 'invoices.manage', 'maintenance.view']);

    signOut();
    $this->postJson('/api/v1/invitations/accept', newAccount($token))->assertNotFound();
});

it('refuses expired, revoked and altered tokens alike', function () {
    $token = inviteAndReadToken($this);

    $this->postJson('/api/v1/invitations/accept', newAccount($token.'x'))->assertNotFound();
    $this->travel(8)->days();
    $this->postJson('/api/v1/invitations/accept', newAccount($token))->assertNotFound();
    $this->travelBack();

    $id = $this->actingAs($this->owner)->getJson('/api/v1/invitations', $this->headers)->json('data.0.id');
    $this->deleteJson("/api/v1/invitations/{$id}", [], $this->headers)->assertNoContent();
    signOut();
    $this->postJson('/api/v1/invitations/accept', newAccount($token))->assertNotFound();
});

it('makes an existing account sign in, and only as the invited address', function () {
    $invited = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = User::create(['name' => 'Chi', 'email' => 'chi@example.test', 'password' => 'correct horse battery']);
    $token = inviteAndReadToken($this, 'bola@example.test');

    $this->postJson('/api/v1/invitations/accept', ['token' => $token])->assertStatus(409);
    $this->actingAs($other, 'web')->postJson('/api/v1/invitations/accept', ['token' => $token])->assertForbidden();
    signOut();
    $this->actingAs($invited, 'web')->postJson('/api/v1/invitations/accept', ['token' => $token])->assertNoContent();
});

it('keeps invitations inside their company', function () {
    inviteAndReadToken($this);
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    /** @var Organisation $other */
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);

    $this->actingAs($bola)->getJson('/api/v1/invitations', ['X-Organisation-Id' => $other->id])
        ->assertOk()->assertJsonPath('total', 0);
    $this->getJson('/api/v1/invitations', $this->headers)->assertNotFound();
});

it('does not invite a member or repeat an open invitation', function () {
    $this->actingAs($this->owner);

    $this->postJson('/api/v1/invitations', ['email' => 'ada@example.test', 'roles' => ['accountant']], $this->headers)->assertStatus(409);
    $this->postJson('/api/v1/invitations', ['email' => 'n@example.test', 'roles' => ['accountant']], $this->headers)->assertCreated();
    $this->postJson('/api/v1/invitations', ['email' => 'N@example.test', 'roles' => ['accountant']], $this->headers)->assertStatus(409);
});

it('resets a password without revealing which addresses exist', function () {
    Notification::fake();

    $this->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.test'])->assertStatus(202);
    Notification::assertNothingSent();
    $this->postJson('/api/v1/auth/password/forgot', ['email' => 'ada@example.test'])->assertStatus(202);

    $token = '';
    Notification::assertSentTo($this->owner, QueuedResetPassword::class, function (QueuedResetPassword $n) use (&$token) {
        $token = $n->token;

        return true;
    });

    $body = ['email' => 'ada@example.test', 'token' => $token, 'password' => 'a brand new password', 'password_confirmation' => 'a brand new password'];
    $this->postJson('/api/v1/auth/password/reset', $body)->assertNoContent();
    $this->postJson('/api/v1/auth/password/reset', $body)->assertStatus(422);
    $this->postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'a brand new password'])->assertNoContent();
});

it('limits attempts per address without pooling requests that have none', function () {
    foreach (range(1, 8) as $_) {
        $this->postJson('/api/v1/invitations/preview', ['token' => 'x'])->assertNotFound();
    }
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'wrong'])->assertStatus(422);
    }
    $this->postJson('/api/v1/auth/login', ['email' => 'ADA@example.test', 'password' => 'wrong'])->assertStatus(429);
});
