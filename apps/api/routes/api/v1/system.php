<?php

use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Public by design: it reports only pass or fail.
Route::get('/health', HealthController::class)->middleware('throttle:health')
    // No session here: health must answer even when Redis is down.
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class);

require __DIR__.'/identity.php';
