<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Database\TenantContext;
use App\Support\Screening\ScreeningProvider;
use App\Support\Signature\SignatureProvider;
use App\Support\Signature\TestSignatureProvider;
use App\Support\Screening\TestScreeningProvider;
use App\Support\Security\Sessions;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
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

        // Every way of signing in passes through here.
        Event::listen(Login::class, function () {
            session()->put(Sessions::SIGNED_IN_AT, Sessions::now());
        });

        ResetPassword::createUrlUsing(fn (User $user, string $token) => rtrim((string) config('app.frontend_url'), '/')
            .'/reset-password#'.http_build_query(['token' => $token, 'email' => $user->email]));

        $this->app->bind(ScreeningProvider::class, fn () => match (config('screening.driver')) {
            'test' => new TestScreeningProvider,
            default => throw new InvalidArgumentException('Unknown screening driver.'),
        });

        $this->app->bind(SignatureProvider::class, fn () => match (config('signature.driver')) {
            'test' => new TestSignatureProvider,
            default => throw new InvalidArgumentException('Unknown signature driver.'),
        });

        RateLimiter::for('auth', function (Request $request) {
            $limits = [Limit::perMinute(30)->by('auth|'.$request->ip())];
            // Guessing against one address is limited further. Requests without one are not pooled together.
            $email = mb_strtolower(trim((string) $request->input('email')));
            if ($email !== '') {
                $limits[] = Limit::perMinute(5)->by('auth|'.$email.'|'.$request->ip());
            }

            return $limits;
        });
        // Signed-in security actions are counted per person.
        RateLimiter::for('security', fn (Request $request) => Limit::perMinute(10)
            ->by('security|'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)
            // Per person once signed in, so an office sharing one address does not share one limit.
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(30)
            ->by('uploads|'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(30)->by('health|'.$request->ip()));
    }
}
