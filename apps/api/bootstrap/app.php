<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\ResolveOrganisation;
use App\Http\Middleware\ResolvePortal;
use App\Http\ProblemDetails;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api/v1/system.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->throttleApi('api');
        $middleware->statefulApi();
        $middleware->alias([
            'organisation' => ResolveOrganisation::class,
            'portal' => ResolvePortal::class,
            'permission' => RequirePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*'));
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/*') ? ProblemDetails::from($e) : null);
    })->create();
