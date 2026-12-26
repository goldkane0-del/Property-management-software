<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Security\Sessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Rejects sessions that the person has since signed out from another one. */
final class EnsureSessionCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && Sessions::revoked($request, $user->sessions_revoked_at)) {
            Sessions::end($request);
        }

        return $next($request);
    }
}
