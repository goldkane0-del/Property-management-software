<?php

namespace App\Support\Portal;

use App\Mail\PortalInvitation;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Invites a tenant or an owner to their portal. As with staff invitations, the token names
 * the organisation and only its hash is stored.
 */
final class PortalInvitations
{
    public function __construct(private readonly TenantContext $context, private readonly Audit $audit) {}

    public function table(string $name): Builder
    {
        return DB::table($name)->where("{$name}.organisation_id", $this->context->organisationId());
    }

    /**
     * Call inside an organisation context. Inviting again replaces the open invitation.
     *
     * @param  'tenant_id'|'owner_id'  $column
     * @param  array{sees_tenants: bool, can_approve: bool}  $rights
     */
    public function invite(string $column, string $subject, string $email, array $rights, string $inviterId): string
    {
        $organisation = Organisation::query()->lockForUpdate()->findOrFail((string) $this->context->organisationId());
        abort_if($this->table('portal_accounts')->join('users', 'users.id', '=', 'portal_accounts.user_id')
            ->where($column, $subject)->whereRaw('lower(users.email) = ?', [$email])->exists(), 409,
            'This person already has access.');
        $this->table('portal_invitations')->where($column, $subject)->whereNull('accepted_at')->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);

        $secret = Str::random(48);
        $id = (string) Str::uuid7();
        DB::table('portal_invitations')->insert($rights + [
            'id' => $id, 'organisation_id' => $organisation->id, $column => $subject, 'email' => $email,
            'token_hash' => hash('sha256', $secret), 'invited_by' => $inviterId, 'expires_at' => now()->addDays(7),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record($inviterId, 'portal.invited', 'portal_invitation', $id, after: ['email' => $email] + $rights);

        // The secret travels in the URL fragment, which browsers do not send to servers.
        $url = rtrim((string) config('app.frontend_url'), '/')."/accept-portal-invitation#{$organisation->id}.{$secret}";
        Mail::to($email)->queue(new PortalInvitation((string) $organisation->getAttribute('name'), $url));

        return $id;
    }

    /**
     * Unknown, used, revoked and expired tokens all give the same answer.
     *
     * @template TResult
     *
     * @param  callable(\stdClass): TResult  $callback
     * @return TResult
     */
    public function withOpen(string $token, callable $callback): mixed
    {
        [$organisation, $secret] = array_pad(explode('.', $token, 2), 2, '');
        abort_unless(Str::isUuid($organisation) && $secret !== '', 404);

        return $this->context->run($organisation, function () use ($secret, $callback) {
            $invitation = $this->table('portal_invitations')->where('token_hash', hash('sha256', $secret))
                ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())
                ->lockForUpdate()->first();
            abort_if($invitation === null, 404);

            /** @var \stdClass $invitation */
            return $callback($invitation);
        });
    }

    /** Call from inside withOpen. */
    public function accept(\stdClass $invitation, User $user): void
    {
        $column = $invitation->tenant_id !== null ? 'tenant_id' : 'owner_id';
        abort_if($this->table('portal_accounts')->where($column, $invitation->{$column})->where('user_id', $user->id)->exists(),
            409, 'You already have access.');
        $id = (string) Str::uuid7();
        DB::table('portal_accounts')->insert([
            'id' => $id, 'organisation_id' => $invitation->organisation_id, 'user_id' => $user->id,
            $column => $invitation->{$column}, 'status' => 'active', 'sees_tenants' => $invitation->sees_tenants,
            'can_approve' => $invitation->can_approve, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->table('portal_invitations')->where('id', $invitation->id)->update(['accepted_at' => now(), 'updated_at' => now()]);
        $this->audit->record($user->id, 'portal.joined', 'portal_account', $id);
    }
}
