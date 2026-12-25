<?php

namespace App\Providers;

use App\Support\Database\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One instance per request or job, never shared between them.
        $this->app->scoped(TenantContext::class);
    }

    public function boot(): void
    {
        // Cookie sessions only: no API tokens are issued, so bearer tokens are ignored.
        Sanctum::getAccessTokenFromRequestUsing(fn () => null);

        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(5)->by('auth|'.strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(30)->by('auth|'.$request->ip()),
        ]);
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(30)->by('health|'.$request->ip()));
    }
}
