<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Membership;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Security\EmailVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

final class AuthController
{
    public function register(Request $request, OrganisationProvisioner $provisioner, EmailVerification $verification): JsonResponse
    {
        abort_unless($request->hasSession(), 400);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(12)],
            'organisation_name' => ['required', 'string', 'max:255'],
        ]);

        $user = DB::transaction(function () use ($data, $provisioner) {
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $provisioner->create($data['organisation_name'], $user->id);

            return $user;
        });

        // A previous user's stored password hash would sign the new one straight out.
        $request->session()->forget('password_hash_web');
        Auth::guard('web')->login($user);
        $verification->send($user);
        $request->session()->regenerate();

        return response()->json(['data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]], 201);
    }

    public function login(Request $request): JsonResponse
    {
        abort_unless($request->hasSession(), 400);
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);

        // A previous user's stored password hash would sign the new one straight out.
        $request->session()->forget('password_hash_web');
        $credentials = ['email' => mb_strtolower(trim($data['email'])), 'password' => $data['password']];
        if (! Auth::guard('web')->validate($credentials)) {
            // One message for a wrong password and an unknown address.
            throw ValidationException::withMessages(['email' => 'These details do not match our records.']);
        }
        $user = User::query()->where('email', $credentials['email'])->firstOrFail();

        if ($user->two_factor_confirmed_at !== null) {
            // Not signed in yet: the session only remembers who passed the password step.
            Auth::guard('web')->logout();
            $request->session()->regenerate();
            $request->session()->put('mfa', ['id' => $user->id, 'at' => now()->getTimestamp()]);

            return response()->json(['data' => ['mfa_required' => true]]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(null, 204);
    }

    public function logout(Request $request, TenantContext $context, Audit $audit): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $companies = $request->hasSession() ? (array) $request->session()->get("companies.{$userId}") : [];

        foreach ($companies as $organisation) {
            $context->run((string) $organisation, function () use ($audit, $userId) {
                $membership = Membership::query()->where('user_id', $userId)->first();
                if ($membership !== null) {
                    $audit->record($userId, 'auth.signed_out', 'membership', $membership->id);
                }
            });
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(null, 204);
    }

    public function me(Request $request, TenantContext $context): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Row level security limits both queries to this user's own memberships.
        [$organisations, $portals] = $context->asUser($user->id, function () use ($user) {
            $ids = Membership::withoutGlobalScope('organisation')
                ->where('user_id', $user->id)->where('status', 'active')->pluck('organisation_id');

            $accounts = DB::table('portal_accounts')->where('user_id', $user->id)->where('status', 'active')->get();
            $names = Organisation::query()->whereIn('id', $accounts->pluck('organisation_id'))->pluck('name', 'id');
            $portals = $accounts->map(fn (\stdClass $a) => ['organisation_id' => $a->organisation_id,
                'organisation' => (string) $names[$a->organisation_id], 'kind' => $a->tenant_id !== null ? 'tenant' : 'owner'])
                ->unique(fn (array $p) => $p['organisation_id'].$p['kind'])->sortBy(['organisation', 'kind'])->values();

            return [Organisation::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']), $portals];
        });

        return response()->json(['data' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->email_verified_at !== null,
            'mfa_enabled' => $user->two_factor_confirmed_at !== null,
            'organisations' => $organisations,
            'portals' => $portals,
        ]]);
    }
}
