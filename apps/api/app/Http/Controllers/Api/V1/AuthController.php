<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Membership;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Database\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

final class AuthController
{
    public function register(Request $request, OrganisationProvisioner $provisioner): JsonResponse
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
        $request->session()->regenerate();

        return response()->json(['data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]], 201);
    }

    public function login(Request $request): JsonResponse
    {
        abort_unless($request->hasSession(), 400);
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);

        // A previous user's stored password hash would sign the new one straight out.
        $request->session()->forget('password_hash_web');
        if (! Auth::guard('web')->attempt(['email' => mb_strtolower(trim($data['email'])), 'password' => $data['password']])) {
            // One message for a wrong password and an unknown address.
            throw ValidationException::withMessages(['email' => 'These details do not match our records.']);
        }

        $request->session()->regenerate();

        return response()->json(null, 204);
    }

    public function logout(Request $request): JsonResponse
    {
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
        $organisations = $context->asUser($user->id, function () use ($user) {
            $ids = Membership::withoutGlobalScope('organisation')
                ->where('user_id', $user->id)->where('status', 'active')->pluck('organisation_id');

            return Organisation::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);
        });

        return response()->json(['data' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'organisations' => $organisations,
        ]]);
    }
}
