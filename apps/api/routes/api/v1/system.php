<?php

use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;

// Public by design: it reports only pass or fail.
Route::get('/health', HealthController::class)->middleware('throttle:health');
