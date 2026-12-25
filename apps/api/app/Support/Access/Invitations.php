<?php

namespace App\Support\Access;

use App\Mail\TeamInvitation;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * A token is "<organisation id>.<secret>": it names the tenant to open, so accepting
 * needs no lookup that bypasses row security. Only the hash is stored.
 */
final class Invitations
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AccessControl $access,
        private readonly Audit $audit,
    ) {}

    /**
     * Call inside an organisation context.
     *
     * @param  list<string>  $roles
     */
    public function invite(string $email, array $roles, string $inviterId): Invitation
    {
        $organisationId = (string) $this->context->organisationId();
        $organisation = Organisation::query()->lockForUpdate()->findOrFail($organisationId);

        $isMember = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organisation_id', $organisationId)->whereRaw('lower(u.email) = ?', [$email])->exists();
        abort_if($isMember, 409, 'This person is already a member.');

        $open = Invitation::query()->whereRaw('lower(email) = ?', [$email])
            ->whereNull('accepted_at')->whereNull('revoked_at')->first();
        abort_if($open !== null && $open->expires_at->isFuture(), 409, 'An invitation is already waiting.');
        $open?->update(['revoked_at' => now()]);

        $secret = Str::random(48);
        $invitation = Invitation::create([
            'email' => $email,
            'roles' => $roles,
            'token_hash' => hash('sha256', $secret),
            'invited_by' => $inviterId,
            'expires_at' => now()->addDays(7),
        ]);
        $this->audit->record($inviterId, 'invitation.created', 'invitation', $invitation->id, after: ['email' => $email, 'roles' => $roles]);

        // The secret travels in the URL fragment, which browsers do not send to servers.
        $url = rtrim((string) config('app.frontend_url'), '/')."/accept-invitation#{$organisationId}.{$secret}";
        Mail::to($email)->queue(new TeamInvitation($organisation->name, $url));

        return $invitation;
    }

    /**
     * Runs the callback with the open invitation for this token, locked, inside its organisation.
     * Unknown, used, revoked and expired tokens all give the same answer.
     *
     * @template TResult
     *
     * @param  callable(Invitation): TResult  $callback
     * @return TResult
     */
    public function withOpen(string $token, callable $callback): mixed
    {
        [$organisationId, $secret] = array_pad(explode('.', $token, 2), 2, '');
        abort_unless(Str::isUuid($organisationId) && $secret !== '', 404);

        return $this->context->run($organisationId, function () use ($secret, $callback) {
            $invitation = Invitation::query()->where('token_hash', hash('sha256', $secret))
                ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())
                ->lockForUpdate()->first();
            abort_if($invitation === null, 404);

            return $callback($invitation);
        });
    }

    /** Call from inside withOpen. */
    public function accept(Invitation $invitation, User $user): void
    {
        abort_if(Membership::query()->where('user_id', $user->id)->exists(), 409, 'You are already a member.');

        $membership = Membership::create(['user_id' => $user->id, 'status' => 'active']);
        $this->access->setRoles($membership, $invitation->roles);
        $invitation->update(['accepted_at' => now()]);
        $this->audit->record($user->id, 'invitation.accepted', 'membership', $membership->id, after: ['roles' => $invitation->roles]);
    }
}
