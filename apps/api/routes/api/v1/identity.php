<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\LegalEntityController;
use App\Http\Controllers\Api\V1\OnboardingController;
use App\Http\Controllers\Api\V1\OrganisationController;
use App\Http\Controllers\Api\V1\PasswordController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\SecurityController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\TeamController;
use App\Http\Middleware\EnsureSessionCurrent;
use App\Http\Middleware\RequireVerifiedEmail;
use App\Support\Access\Permissions as P;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/password/forgot', [PasswordController::class, 'forgot']);
    Route::post('/auth/password/reset', [PasswordController::class, 'reset']);
    Route::post('/invitations/preview', [InvitationController::class, 'preview']);
    Route::post('/invitations/accept', [InvitationController::class, 'accept']);
    Route::post('/auth/email/verify', [SecurityController::class, 'verifyEmail']);
    Route::post('/auth/mfa/challenge', [SecurityController::class, 'challenge']);
});

Route::middleware(['auth:sanctum', EnsureSessionCurrent::class])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::middleware('throttle:security')->group(function () {
        Route::post('/auth/email/resend', [SecurityController::class, 'resendVerification']);
        Route::post('/auth/mfa/setup', [SecurityController::class, 'setup']);
        Route::post('/auth/mfa/confirm', [SecurityController::class, 'confirm']);
        Route::delete('/auth/mfa', [SecurityController::class, 'disable']);
        Route::post('/auth/sessions/revoke', [SecurityController::class, 'revokeSessions']);
    });
    Route::post('/organisations', [OrganisationController::class, 'store']);

    // Everything below acts inside the organisation named by X-Organisation-Id.
    Route::middleware('organisation')->group(function () {
        Route::get('/organisation', [OrganisationController::class, 'show']);
        Route::patch('/organisation', [OrganisationController::class, 'update'])->middleware('permission:'.P::ORGANISATION_UPDATE);

        // Setup creates records, so it needs the right to create each of them.
        Route::post('/organisation/onboarding', OnboardingController::class)->middleware([
            'permission:'.P::ORGANISATION_UPDATE, 'permission:'.P::LEGAL_ENTITIES_MANAGE, 'permission:'.P::BRANCHES_MANAGE,
        ]);

        Route::get('/branches', [BranchController::class, 'index']);
        Route::middleware('permission:'.P::BRANCHES_MANAGE)->group(function () {
            Route::post('/branches', [BranchController::class, 'store']);
            Route::patch('/branches/{id}', [BranchController::class, 'update'])->whereUuid('id');
            Route::delete('/branches/{id}', [BranchController::class, 'archive'])->whereUuid('id');
        });

        Route::get('/legal-entities', [LegalEntityController::class, 'index'])->middleware('permission:'.P::LEGAL_ENTITIES_VIEW);
        Route::post('/legal-entities', [LegalEntityController::class, 'store'])->middleware('permission:'.P::LEGAL_ENTITIES_MANAGE);

        Route::middleware('permission:'.P::ROLES_MANAGE)->group(function () {
            Route::post('/roles', [RoleController::class, 'store']);
            Route::patch('/roles/{id}', [RoleController::class, 'update'])->whereUuid('id');
            Route::delete('/roles/{id}', [RoleController::class, 'destroy'])->whereUuid('id');
        });

        Route::patch('/legal-entities/{id}', [LegalEntityController::class, 'update'])->whereUuid('id')->middleware('permission:'.P::LEGAL_ENTITIES_MANAGE);

        Route::middleware('permission:'.P::TEAM_VIEW)->group(function () {
            Route::get('/staff', [StaffController::class, 'index']);
            Route::get('/roles', [RoleController::class, 'index']);
            Route::get('/staff/directory', [StaffController::class, 'directory']);
            Route::get('/teams', [TeamController::class, 'index']);
        });
        Route::middleware('permission:'.P::TEAM_MANAGE)->group(function () {
            Route::patch('/staff/{id}', [StaffController::class, 'updateProfile'])->whereUuid('id');
            Route::post('/teams', [TeamController::class, 'store']);
            Route::patch('/teams/{id}', [TeamController::class, 'update'])->whereUuid('id');
            Route::delete('/teams/{id}', [TeamController::class, 'destroy'])->whereUuid('id');
            Route::put('/staff/{id}/roles', [StaffController::class, 'setRoles'])->whereUuid('id');
            Route::post('/staff/{id}/sign-out', [StaffController::class, 'signOut'])->whereUuid('id');
            Route::put('/staff/{id}/status', [StaffController::class, 'setStatus'])->whereUuid('id');
            Route::get('/invitations', [InvitationController::class, 'index']);
            Route::post('/invitations', [InvitationController::class, 'store'])->middleware(RequireVerifiedEmail::class);
            Route::delete('/invitations/{id}', [InvitationController::class, 'revoke'])->whereUuid('id');
        });

        Route::get('/activity-logs', [StaffController::class, 'activity'])->middleware('permission:'.P::AUDIT_VIEW);
    });
});
