<?php

use App\Mail\VerifyEmailAddress;
use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Security\Sessions;
use App\Support\Security\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    Mail::fake();
    $this->withHeader('Origin', 'http://localhost:5173');
    $this->user = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->user->id);
});

function sessionEnds(): void
{
    auth('web')->logout();
    app('auth')->forgetGuards();
    session()->flush();
}

/** Turns on two-step sign-in and returns the secret and recovery codes. */
function enrol(object $test): array
{
    $test->actingAs($test->user, 'web');
    $secret = $test->postJson('/api/v1/auth/mfa/setup', ['password' => 'correct horse battery'])->assertOk()->json('data.secret');
    $code = app(Totp::class)->codeAt($secret, intdiv(now()->getTimestamp(), 30));
    $recovery = $test->postJson('/api/v1/auth/mfa/confirm', ['code' => $code])->assertOk()->json('data.recovery_codes');
    sessionEnds();

    return [$secret, $recovery];
}

it('will not send invitations until the address is confirmed', function () {
    $headers = ['X-Organisation-Id' => $this->organisation->id];
    $body = ['email' => 'new@example.test', 'roles' => ['accountant']];
    $this->actingAs($this->user, 'web')->postJson('/api/v1/invitations', $body, $headers)->assertForbidden();

    $this->postJson('/api/v1/auth/email/resend')->assertStatus(202);
    $url = '';
    Mail::assertQueued(VerifyEmailAddress::class, function (VerifyEmailAddress $mail) use (&$url) {
        $url = $mail->url;

        return true;
    });
    parse_str(explode('#', $url)[1], $link);

    $this->postJson('/api/v1/auth/email/verify', ['signature' => 'forged'] + $link)->assertNotFound();
    $this->postJson('/api/v1/auth/email/verify', $link)->assertNoContent();
    $this->actingAs($this->user->refresh(), 'web')->postJson('/api/v1/invitations', $body, $headers)->assertCreated();
});

it('needs the second step once two-step sign-in is on', function () {
    [$secret] = enrol($this);

    $this->postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'correct horse battery'])
        ->assertOk()->assertJsonPath('data.mfa_required', true);
    $this->assertGuest('web');

    $this->postJson('/api/v1/auth/mfa/challenge', ['code' => '000000'])->assertStatus(422);
    $this->travel(60)->seconds();
    $code = app(Totp::class)->codeAt($secret, intdiv(now()->getTimestamp(), 30));
    $this->postJson('/api/v1/auth/mfa/challenge', ['code' => $code])->assertNoContent();
    $this->assertAuthenticated('web');
});

it('accepts each recovery code once', function () {
    [, $recovery] = enrol($this);
    $login = ['email' => 'ada@example.test', 'password' => 'correct horse battery'];

    $this->postJson('/api/v1/auth/login', $login)->assertOk();
    $this->postJson('/api/v1/auth/mfa/challenge', ['recovery_code' => $recovery[0]])->assertNoContent();
    sessionEnds();
    $this->postJson('/api/v1/auth/login', $login)->assertOk();
    $this->postJson('/api/v1/auth/mfa/challenge', ['recovery_code' => $recovery[0]])->assertStatus(422);
});

it('does not accept a challenge without the password step, or after it has lapsed', function () {
    [, $recovery] = enrol($this);

    $this->postJson('/api/v1/auth/mfa/challenge', ['recovery_code' => $recovery[0]])->assertUnauthorized();
    $this->postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->travel(6)->minutes();
    $this->postJson('/api/v1/auth/mfa/challenge', ['recovery_code' => $recovery[0]])->assertUnauthorized();
});

it('locks the second step after repeated wrong codes', function () {
    enrol($this);
    $this->postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'correct horse battery']);

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/mfa/challenge', ['code' => '000000'])->assertStatus(422);
    }
    $this->postJson('/api/v1/auth/mfa/challenge', ['code' => '000000'])->assertStatus(429);
});

it('keeps the secret encrypted and asks for the password to change it', function () {
    [$secret] = enrol($this);

    expect(DB::table('users')->value('two_factor_secret'))->not->toContain($secret);
    // actingAs() skips the sign-in that stamps a session, so stamp it as signing in would.
    $this->actingAs($this->user->refresh(), 'web')->withSession([Sessions::SIGNED_IN_AT => Sessions::now()])
        ->deleteJson('/api/v1/auth/mfa', ['password' => 'wrong'])->assertStatus(422);
    $this->deleteJson('/api/v1/auth/mfa', ['password' => 'correct horse battery'])->assertNoContent();
});
