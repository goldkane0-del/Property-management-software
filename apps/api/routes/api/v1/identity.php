<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\LegalEntityController;
use App\Http\Controllers\Api\V1\OrganisationController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Support\Access\Permissions as P;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/organisations', [OrganisationController::class, 'store']);

    // Everything below acts inside the organisation named by X-Organisation-Id.
    Route::middleware('organisation')->group(function () {
        Route::get('/organisation', [OrganisationController::class, 'show']);
        Route::patch('/organisation', [OrganisationController::class, 'update'])->middleware('permission:'.P::ORGANISATION_UPDATE);

        Route::get('/branches', [BranchController::class, 'index']);
        Route::middleware('permission:'.P::BRANCHES_MANAGE)->group(function () {
            Route::post('/branches', [BranchController::class, 'store']);
            Route::patch('/branches/{id}', [BranchController::class, 'update'])->whereUuid('id');
            Route::delete('/branches/{id}', [BranchController::class, 'archive'])->whereUuid('id');
        });

        Route::get('/legal-entities', [LegalEntityController::class, 'index'])->middleware('permission:'.P::LEGAL_ENTITIES_VIEW);
        Route::post('/legal-entities', [LegalEntityController::class, 'store'])->middleware('permission:'.P::LEGAL_ENTITIES_MANAGE);

        Route::middleware('permission:'.P::TEAM_VIEW)->group(function () {
            Route::get('/staff', [StaffController::class, 'index']);
            Route::get('/roles', [StaffController::class, 'roles']);
        });
        Route::middleware('permission:'.P::TEAM_MANAGE)->group(function () {
            Route::put('/staff/{id}/roles', [StaffController::class, 'setRoles'])->whereUuid('id');
            Route::put('/staff/{id}/status', [StaffController::class, 'setStatus'])->whereUuid('id');
        });

        Route::get('/activity-logs', [StaffController::class, 'activity'])->middleware('permission:'.P::AUDIT_VIEW);
    });
});
