<?php

namespace App\Http\Middleware;

use App\Support\Database\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admits a tenant or owner to their portal. The records they may see are put on the request;
 * every portal query is limited to them. "deferred" works as for staff routes.
 */
final class ResolvePortal
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next, string $kind, ?string $mode = null): Response
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        abort_unless(Str::isUuid($organisation), 404);
        $user = (string) $request->user()?->getAuthIdentifier();
        $column = $kind === 'owner' ? 'owner_id' : 'tenant_id';

        try {
            $response = $this->context->run($organisation, function () use ($request, $next, $user, $column, $mode, $organisation) {
                $accounts = DB::table('portal_accounts')->where('organisation_id', $organisation)
                    ->where('user_id', $user)->where('status', 'active')->whereNotNull($column)->get();
                // The same answer for an unknown company and one you have no part in.
                abort_if($accounts->isEmpty(), 404);
                $request->attributes->set('portal_ids', $accounts->pluck($column)->all());
                $request->attributes->set('portal_accounts', $accounts->keyBy($column)->all());

                if ($mode === 'deferred') {
                    return new Response;
                }
                $response = $next($request);
                if ($response->getStatusCode() >= 400) {
                    throw new RollbackWithResponse($response);
                }

                return $response;
            }, userId: $user);

            return $mode === 'deferred' ? $next($request) : $response;
        } catch (RollbackWithResponse $rollback) {
            return $rollback->response;
        }
    }
}
