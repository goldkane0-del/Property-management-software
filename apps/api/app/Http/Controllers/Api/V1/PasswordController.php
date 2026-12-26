<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;
use App\Support\Security\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password as Broker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

final class PasswordController
{
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        Broker::sendResetLink(['email' => mb_strtolower(trim($data['email']))]);

        // The same answer whether or not the address has an account.
        return response()->json(null, 202);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(12)],
        ]);
        $data['email'] = mb_strtolower(trim($data['email']));

        $status = Broker::reset($data, function (User $user, string $password) {
            // The emailed reset link also proves the address is theirs.
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
                'sessions_revoked_at' => Sessions::now(),
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
        });

        if ($status !== Broker::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired.']);
        }

        return response()->json(null, 204);
    }
}
