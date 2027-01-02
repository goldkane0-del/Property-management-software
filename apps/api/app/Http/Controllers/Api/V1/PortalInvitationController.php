<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Organisation;
use App\Models\User;
use App\Support\Portal\PortalInvitations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

final class PortalInvitationController
{
    public function __construct(private readonly PortalInvitations $invitations) {}

    public function preview(Request $request): JsonResponse
    {
        $token = $request->validate(['token' => ['required', 'string', 'max:200']])['token'];

        return $this->invitations->withOpen($token, fn (\stdClass $invitation) => response()->json(['data' => [
            'organisation' => Organisation::query()->findOrFail($invitation->organisation_id)->getAttribute('name'),
            'email' => $invitation->email,
            'has_account' => User::query()->whereRaw('lower(email) = ?', [$invitation->email])->exists(),
        ]]));
    }

    public function accept(Request $request): JsonResponse
    {
        abort_unless($request->hasSession(), 400);
        $token = $request->validate(['token' => ['required', 'string', 'max:200']])['token'];
        /** @var User|null $signedIn */
        $signedIn = Auth::guard('web')->user();

        $user = $this->invitations->withOpen($token, function (\stdClass $invitation) use ($request, $signedIn) {
            if ($signedIn !== null) {
                abort_unless(mb_strtolower($signedIn->email) === $invitation->email, 403, 'This invitation is for another address.');
                $user = $signedIn;
            } else {
                $exists = User::query()->whereRaw('lower(email) = ?', [$invitation->email])->exists();
                abort_if($exists, 409, 'Sign in to accept this invitation.');
                $data = $request->validate([
                    'name' => ['required', 'string', 'max:255'],
                    'password' => ['required', 'confirmed', Password::min(12)],
                ]);
                // The emailed token proves control of the address.
                $user = User::create(['name' => $data['name'], 'email' => $invitation->email, 'password' => $data['password']]);
                $user->forceFill(['email_verified_at' => now()])->save();
            }
            $this->invitations->accept($invitation, $user);

            return $user;
        });

        if ($signedIn === null) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }

        return response()->json(null, 204);
    }
}
