<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Deny by default: the permission must have been granted by one of the member's roles. */
final class RequirePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        abort_unless(in_array($permission, (array) $request->attributes->get('permissions'), true), 403);

        return $next($request);
    }
}
