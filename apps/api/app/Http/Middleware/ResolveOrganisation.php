<?php

namespace App\Http\Middleware;

use App\Models\Membership;
use App\Models\User;
use App\Support\Access\AccessControl;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Security\Sessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accepts X-Organisation-Id only for an active member, and runs the request in that
 * organisation's transaction. Error responses roll the transaction back.
 */
final class ResolveOrganisation
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AccessControl $access,
        private readonly Audit $audit,
    ) {}

    /**
     * With "deferred", the checks run in their own transaction and the request continues
     * outside it. Such a controller opens its own, so none is held while talking to storage.
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        abort_unless(Str::isUuid($organisation), 404);
        $userId = (string) $request->user()?->getAuthIdentifier();

        // One sign-in entry for each company a session opens.
        $seen = "companies.{$userId}";
        $first = $request->hasSession() && ! in_array($organisation, (array) $request->session()->get($seen), true);

        try {
            $response = $this->context->run($organisation, function () use ($request, $next, $userId, $first, $mode) {
                $membership = Membership::query()->where('user_id', $userId)->where('status', 'active')->first();
                // The same answer for an unknown company and someone else's.
                abort_if($membership === null, 404);
                if (Sessions::revoked($request, $membership->sessions_revoked_at)) {
                    Sessions::end($request);
                }

                $request->attributes->set('membership', $membership);
                $request->attributes->set('permissions', $this->access->permissionsOf($membership->id));

                // Until two-step sign-in is on, only the company summary is readable.
                $user = $request->user();
                $mfaRequired = $user instanceof User && $user->two_factor_confirmed_at === null
                    && array_intersect($this->access->rolesOf($membership->id), (array) config('security.mfa_roles')) !== [];
                $request->attributes->set('mfa_required', $mfaRequired);
                abort_if($mfaRequired && ! ($request->isMethod('GET') && $request->is('api/v1/organisation')),
                    403, 'Turn on two-step sign-in to use this company.');

                if ($first) {
                    $this->audit->record($userId, 'auth.signed_in', 'membership', $membership->id);
                }

                if ($mode === 'deferred') {
                    return new \Symfony\Component\HttpFoundation\Response;
                }

                $response = $next($request);

                if ($response->getStatusCode() >= 400) {
                    throw new RollbackWithResponse($response);
                }

                return $response;
            }, userId: $userId);

            if ($first) {
                $request->session()->push($seen, $organisation);
            }

            return $mode === 'deferred' ? $next($request) : $response;
        } catch (RollbackWithResponse $rollback) {
            return $rollback->response;
        }
    }
}
