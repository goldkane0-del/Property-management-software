<?php

namespace App\Http\Middleware;

use App\Models\Membership;
use App\Support\Access\AccessControl;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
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

    public function handle(Request $request, Closure $next): Response
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        abort_unless(Str::isUuid($organisation), 404);
        $userId = (string) $request->user()?->getAuthIdentifier();

        // One sign-in entry for each company a session opens.
        $seen = "companies.{$userId}";
        $first = $request->hasSession() && ! in_array($organisation, (array) $request->session()->get($seen), true);

        try {
            $response = $this->context->run($organisation, function () use ($request, $next, $userId, $first) {
                $membership = Membership::query()->where('user_id', $userId)->where('status', 'active')->first();
                // The same answer for an unknown company and someone else's.
                abort_if($membership === null, 404);

                $request->attributes->set('membership', $membership);
                $request->attributes->set('permissions', $this->access->permissionsOf($membership->id));

                if ($first) {
                    $this->audit->record($userId, 'auth.signed_in', 'membership', $membership->id);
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

            return $response;
        } catch (RollbackWithResponse $rollback) {
            return $rollback->response;
        }
    }
}
