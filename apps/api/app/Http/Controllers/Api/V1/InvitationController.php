<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Access\AccessControl;
use App\Support\Access\Invitations;
use App\Support\Access\Permissions;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class InvitationController
{
    public function __construct(private readonly Invitations $invitations) {}

    public function index(): JsonResponse
    {
        return response()->json(Invitation::query()->whereNull('accepted_at')->whereNull('revoked_at')
            ->orderByDesc('created_at')->paginate(25, ['id', 'email', 'roles', 'expires_at']));
    }

    public function store(Request $request, AccessControl $access, TenantContext $context): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'key')->where('organisation_id', $context->organisationId())],
        ]);
        /** @var list<string> $roles */
        $roles = array_values($data['roles']);

        if (in_array(Permissions::OWNER_ROLE, $roles, true)) {
            /** @var Membership $actor */
            $actor = $request->attributes->get('membership');
            abort_unless(in_array(Permissions::OWNER_ROLE, $access->rolesOf($actor->id), true), 403);
        }

        $held = (array) $request->attributes->get('permissions');
        abort_if(array_diff($access->permissionsForRoles($roles), $held) !== [], 403);

        $invitation = $this->invitations->invite($data['email'], $roles, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => ['id' => $invitation->id, 'email' => $invitation->email, 'roles' => $roles]], 201);
    }

    public function revoke(Request $request, string $id, Audit $audit): JsonResponse
    {
        $invitation = Invitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->lockForUpdate()->findOrFail($id);
        $invitation->update(['revoked_at' => now()]);
        $audit->record((string) $request->user()?->getAuthIdentifier(), 'invitation.revoked', 'invitation', $invitation->id);

        return response()->json(null, 204);
    }

    /** What the holder of a link may see before accepting. */
    public function preview(Request $request, TenantContext $context): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:200']]);

        return $this->invitations->withOpen($data['token'], fn (Invitation $invitation) => response()->json(['data' => [
            'organisation' => Organisation::query()->findOrFail($context->organisationId())->name,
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

        $user = $this->invitations->withOpen($token, function (Invitation $invitation) use ($request, $signedIn) {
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
