<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;
use App\Support\Security\EmailVerification;
use App\Support\Security\Sessions;
use App\Support\Security\Totp;
use App\Support\Security\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

final class SecurityController
{
    public function resendVerification(Request $request, EmailVerification $verification): JsonResponse
    {
        $user = $this->user($request);
        if ($user->email_verified_at === null) {
            $verification->send($user);
        }

        return response()->json(null, 202);
    }

    public function verifyEmail(Request $request, EmailVerification $verification): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'], 'expires' => ['required', 'integer'], 'signature' => ['required', 'string'],
        ]);
        abort_unless($verification->confirm($data['id'], (int) $data['expires'], $data['signature']), 404);

        return response()->json(null, 204);
    }

    /** Starts enrolment. Nothing changes at sign-in until a code is confirmed. */
    public function setup(Request $request, Totp $totp): JsonResponse
    {
        $user = $this->confirmPassword($request);
        abort_if($user->two_factor_confirmed_at !== null, 409, 'Two-step sign-in is already on.');

        $secret = $totp->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret])->save();

        return response()->json(['data' => [
            'secret' => $secret,
            'uri' => $totp->uri($secret, $user->email, (string) config('app.name')),
        ]]);
    }

    public function confirm(Request $request, Totp $totp, TwoFactor $twoFactor): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'digits:6']])['code'];
        $user = $this->user($request);
        abort_if($user->two_factor_secret === null || $user->two_factor_confirmed_at !== null, 409);

        $step = $totp->verify($user->two_factor_secret, $code, now()->getTimestamp());
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'That code is not correct.']);
        }
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step])->save();
        // Sessions opened with a password alone end now.
        $this->endOtherSessions($request, $user);

        return response()->json(['data' => ['recovery_codes' => $twoFactor->newRecoveryCodes($user)]]);
    }

    public function disable(Request $request): JsonResponse
    {
        $this->confirmPassword($request)->forceFill([
            'two_factor_secret' => null, 'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null, 'two_factor_last_step' => null,
        ])->save();

        return response()->json(null, 204);
    }

    /** The second step of signing in, after a correct password. */
    public function challenge(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        abort_unless($request->hasSession(), 400);
        $data = $request->validate([
            'code' => ['required_without:recovery_code', 'nullable', 'digits:6'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);

        /** @var array{id: string, at: int}|null $pending */
        $pending = $request->session()->get('mfa');
        abort_if($pending === null || $pending['at'] < now()->subMinutes(5)->getTimestamp(), 401, 'Sign in again.');

        // Counted per account, so new sessions or addresses do not reset the limit.
        $key = 'mfa|'.$pending['id'];
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429);

        if (! $twoFactor->consume($pending['id'], $data['code'] ?? null, $data['recovery_code'] ?? null)) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['code' => 'That code is not correct.']);
        }

        RateLimiter::clear($key);
        $request->session()->forget(['mfa', 'password_hash_web']);
        Auth::guard('web')->loginUsingId($pending['id']);
        $request->session()->regenerate();

        return response()->json(null, 204);
    }

    public function revokeSessions(Request $request): JsonResponse
    {
        $this->endOtherSessions($request, $this->user($request));

        return response()->json(null, 204);
    }

    private function endOtherSessions(Request $request, User $user): void
    {
        $now = Sessions::now();
        $user->forceFill(['sessions_revoked_at' => $now])->save();
        if ($request->hasSession()) {
            $request->session()->put(Sessions::SIGNED_IN_AT, $now);
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function confirmPassword(Request $request): User
    {
        $password = $request->validate(['password' => ['required', 'string']])['password'];
        $user = $this->user($request);

        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => 'That password is not correct.']);
        }

        return $user;
    }
}
