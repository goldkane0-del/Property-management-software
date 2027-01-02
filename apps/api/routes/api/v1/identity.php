<?php

use App\Http\Controllers\Api\V1\AccountingSettingsController;
use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BillController;
use App\Http\Controllers\Api\V1\BillingController;
use App\Http\Controllers\Api\V1\BooksController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\DistributionController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\FeatureController;
use App\Http\Controllers\Api\V1\GatewayController;
use App\Http\Controllers\Api\V1\InspectionController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\JournalController;
use App\Http\Controllers\Api\V1\LeaseController;
use App\Http\Controllers\Api\V1\LegalEntityController;
use App\Http\Controllers\Api\V1\MaintenanceFileController;
use App\Http\Controllers\Api\V1\MaintenanceRequestController;
use App\Http\Controllers\Api\V1\MaintenanceSummaryController;
use App\Http\Controllers\Api\V1\ManagementFeeController;
use App\Http\Controllers\Api\V1\OnboardingController;
use App\Http\Controllers\Api\V1\OrganisationController;
use App\Http\Controllers\Api\V1\OwnershipController;
use App\Http\Controllers\Api\V1\OwnerStatementController;
use App\Http\Controllers\Api\V1\PasswordController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PayoutController;
use App\Http\Controllers\Api\V1\PeopleController;
use App\Http\Controllers\Api\V1\PhotoController;
use App\Http\Controllers\Api\V1\Portal\OwnerPortalController;
use App\Http\Controllers\Api\V1\Portal\PortalDocumentController;
use App\Http\Controllers\Api\V1\Portal\TenantPortalController;
use App\Http\Controllers\Api\V1\PortalAccessController;
use App\Http\Controllers\Api\V1\PortalInvitationController;
use App\Http\Controllers\Api\V1\PortfolioController;
use App\Http\Controllers\Api\V1\PropertyController;
use App\Http\Controllers\Api\V1\ReconciliationController;
use App\Http\Controllers\Api\V1\RevaluationController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\SecurityController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\TeamController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\VendorController;
use App\Http\Controllers\Api\V1\WebhookController;
use App\Http\Controllers\Api\V1\WorkOrderController;
use App\Http\Middleware\EnsureSessionCurrent;
use App\Http\Middleware\RequireVerifiedEmail;
use App\Support\Access\Permissions as P;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Called by Stripe and Paystack, with no session. Each one checks the sender's signature.
Route::withoutMiddleware(EnsureFrontendRequestsAreStateful::class)->group(function () {
    Route::post('/webhooks/stripe', [WebhookController::class, 'stripe']);
    Route::post('/webhooks/paystack/{id}', [WebhookController::class, 'paystack'])->whereUuid('id');
});

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/password/forgot', [PasswordController::class, 'forgot']);
    Route::post('/auth/password/reset', [PasswordController::class, 'reset']);
    Route::post('/invitations/preview', [InvitationController::class, 'preview']);
    Route::post('/invitations/accept', [InvitationController::class, 'accept']);
    Route::post('/portal-invitations/preview', [PortalInvitationController::class, 'preview']);
    Route::post('/portal-invitations/accept', [PortalInvitationController::class, 'accept']);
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

    // Files: the organisation is checked first, then storage is used with no transaction open.
    Route::middleware('organisation:deferred')->group(function () {
        Route::get('/documents/{id}/versions/{number}/download', [DocumentController::class, 'download'])
            ->whereUuid('id')->whereNumber('number')->middleware('permission:'.P::DOCUMENTS_VIEW);
        Route::get('/photos/{id}', [PhotoController::class, 'show'])->whereUuid('id')->middleware('permission:'.P::PROPERTIES_VIEW);
        Route::middleware('permission:'.P::PROPERTIES_MANAGE)->group(function () {
            Route::post('/properties/{propertyId}/photos', [PhotoController::class, 'store'])
                ->whereUuid('propertyId')->middleware('throttle:uploads');
            Route::delete('/photos/{id}', [PhotoController::class, 'destroy'])->whereUuid('id');
        });
        Route::middleware(['permission:'.P::DOCUMENTS_MANAGE, 'throttle:uploads'])->group(function () {
            Route::post('/documents', [DocumentController::class, 'store']);
            Route::post('/documents/{id}/versions', [DocumentController::class, 'storeVersion'])->whereUuid('id');
        });
    });

    // Screening calls a provider, so it too runs with no transaction open.
    Route::post('/applications/{id}/screening', [ApplicationController::class, 'screen'])->whereUuid('id')
        ->middleware(['organisation:deferred', 'permission:'.P::TENANTS_MANAGE, 'throttle:security']);

    Route::post('/leases/{id}/signature-requests', [LeaseController::class, 'requestSignature'])->whereUuid('id')
        ->middleware(['organisation:deferred', 'permission:'.P::LEASES_MANAGE, 'throttle:security']);

    // Connecting a provider and making payment links call that provider, so no transaction is open.
    Route::middleware(['organisation:deferred', 'permission:'.P::ORGANISATION_UPDATE, 'throttle:security'])->group(function () {
        Route::post('/gateway-accounts', [GatewayController::class, 'store']);
        Route::post('/gateway-accounts/{id}/check', [GatewayController::class, 'check'])->whereUuid('id');
    });
    Route::middleware(['organisation:deferred', 'permission:'.P::INVOICES_MANAGE])->group(function () {
        Route::post('/checkouts', [CheckoutController::class, 'store']);
        Route::post('/checkouts/{id}/check', [CheckoutController::class, 'check'])->whereUuid('id');
    });

    // Files for work orders, inspections and contractors: storage is used with no transaction open.
    Route::middleware('organisation:deferred')->group(function () {
        Route::post('/{subject}/{id}/files', [MaintenanceFileController::class, 'store'])
            ->whereIn('subject', ['vendors', 'work-orders', 'inspections'])->whereUuid('id')->middleware('throttle:uploads');
        Route::get('/maintenance-files/{id}', [MaintenanceFileController::class, 'show'])->whereUuid('id');
    });

    // Tenant and owner portals. A portal account grants nothing on any staff route.
    Route::prefix('/portal/tenant')->group(function () {
        Route::middleware('portal:tenant')->group(function () {
            Route::get('/overview', [TenantPortalController::class, 'overview']);
            Route::get('/leases/{id}', [TenantPortalController::class, 'account'])->whereUuid('id');
            Route::get('/requests', [TenantPortalController::class, 'requests']);
            Route::post('/requests', [TenantPortalController::class, 'report'])->middleware('throttle:uploads');
        });
        Route::middleware(['portal:tenant,deferred', 'throttle:security'])->group(function () {
            Route::post('/checkouts', [TenantPortalController::class, 'pay']);
            Route::post('/checkouts/{id}/check', [TenantPortalController::class, 'check'])->whereUuid('id');
        });
    });
    Route::prefix('/portal/owner')->middleware('portal:owner')->group(function () {
        Route::get('/overview', [OwnerPortalController::class, 'overview']);
        Route::get('/statement', [OwnerPortalController::class, 'statement']);
        Route::get('/work-orders', [OwnerPortalController::class, 'workOrders']);
        Route::post('/work-orders/{id}/approve', [OwnerPortalController::class, 'approve'])->whereUuid('id');
    });
    foreach (['tenant', 'owner'] as $kind) {
        Route::get("/portal/{$kind}/documents", [PortalDocumentController::class, 'index'])
            ->middleware("portal:{$kind}");
        Route::get("/portal/{$kind}/documents/{id}/download", [PortalDocumentController::class, 'download'])
            ->whereUuid('id')->middleware("portal:{$kind},deferred");
    }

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
            Route::put('/staff/{id}/scopes', [StaffController::class, 'setScopes'])->whereUuid('id');
            Route::post('/staff/{id}/sign-out', [StaffController::class, 'signOut'])->whereUuid('id');
            Route::put('/staff/{id}/status', [StaffController::class, 'setStatus'])->whereUuid('id');
            Route::get('/invitations', [InvitationController::class, 'index']);
            Route::post('/invitations', [InvitationController::class, 'store'])->middleware(RequireVerifiedEmail::class);
            Route::delete('/invitations/{id}', [InvitationController::class, 'revoke'])->whereUuid('id');
        });

        Route::middleware('permission:'.P::PROPERTIES_VIEW)->group(function () {
            Route::get('/properties', [PropertyController::class, 'index']);
            Route::get('/properties/summary', [PropertyController::class, 'summary']);
            Route::get('/properties/{id}', [PropertyController::class, 'show'])->whereUuid('id');
            Route::get('/units/{id}/history', [UnitController::class, 'history'])->whereUuid('id');
            Route::get('/properties/{propertyId}/photos', [PhotoController::class, 'index'])->whereUuid('propertyId');
            Route::get('/properties/{propertyId}/amenities', [FeatureController::class, 'show'])->whereUuid('propertyId');
            Route::get('/amenities', [FeatureController::class, 'amenities']);
            Route::get('/properties/{propertyId}/valuations', [FeatureController::class, 'valuations'])
                ->whereUuid('propertyId')->middleware('permission:'.P::VALUATIONS_VIEW);
        });
        Route::middleware('permission:'.P::PROPERTIES_MANAGE)->group(function () {
            Route::patch('/properties/{id}', [PropertyController::class, 'update'])->whereUuid('id');
            Route::post('/properties/{propertyId}/buildings', [UnitController::class, 'storeBuilding'])->whereUuid('propertyId');
            Route::delete('/buildings/{id}', [UnitController::class, 'destroyBuilding'])->whereUuid('id');
            Route::post('/properties/{propertyId}/units', [UnitController::class, 'store'])->whereUuid('propertyId');
            Route::patch('/units/{id}', [UnitController::class, 'update'])->whereUuid('id');
            Route::delete('/units/{id}', [UnitController::class, 'archive'])->whereUuid('id');
            Route::post('/amenities', [FeatureController::class, 'storeAmenity']);
            Route::put('/properties/{propertyId}/amenities', [FeatureController::class, 'link'])->whereUuid('propertyId');
            Route::post('/properties/{propertyId}/valuations', [FeatureController::class, 'storeValuation'])
                ->whereUuid('propertyId')->middleware('permission:'.P::VALUATIONS_VIEW);
            Route::delete('/valuations/{id}', [FeatureController::class, 'destroyValuation'])
                ->whereUuid('id')->middleware('permission:'.P::VALUATIONS_VIEW);
        });
        Route::middleware('permission:'.P::PROPERTIES_CREATE)->group(function () {
            Route::post('/properties', [PropertyController::class, 'store']);
            Route::post('/properties/{id}/archive', [PropertyController::class, 'archive'])->whereUuid('id');
            Route::post('/properties/{id}/restore', [PropertyController::class, 'restore'])->whereUuid('id');
            Route::delete('/properties/{id}', [PropertyController::class, 'destroy'])->whereUuid('id');
        });
        Route::get('/portfolios', [PortfolioController::class, 'index'])->middleware('permission:'.P::PORTFOLIOS_VIEW);
        Route::patch('/portfolios/{id}', [PortfolioController::class, 'update'])->whereUuid('id')->middleware('permission:'.P::PORTFOLIOS_EDIT);
        Route::middleware('permission:'.P::PORTFOLIOS_MANAGE)->group(function () {
            Route::post('/portfolios', [PortfolioController::class, 'store']);
            Route::put('/portfolios/{id}/properties', [PortfolioController::class, 'setProperties'])->whereUuid('id');
            Route::delete('/portfolios/{id}', [PortfolioController::class, 'destroy'])->whereUuid('id');
        });

        Route::middleware('permission:'.P::DOCUMENTS_VIEW)->group(function () {
            Route::get('/documents', [DocumentController::class, 'index']);
            Route::get('/documents/{id}', [DocumentController::class, 'show'])->whereUuid('id');
        });
        Route::middleware('permission:'.P::DOCUMENTS_MANAGE)->group(function () {
            Route::patch('/documents/{id}', [DocumentController::class, 'update'])->whereUuid('id');
            Route::put('/documents/{id}/sharing', [DocumentController::class, 'share'])->whereUuid('id');
            Route::delete('/documents/{id}', [DocumentController::class, 'archive'])->whereUuid('id');
        });

        foreach (['owners' => [P::OWNERS_VIEW, P::OWNERS_MANAGE], 'tenants' => [P::TENANTS_VIEW, P::TENANTS_MANAGE]] as $people => [$view, $manage]) {
            Route::middleware('permission:'.$view)->group(function () use ($people) {
                Route::get("/{$people}", [PeopleController::class, 'index']);
                Route::get("/{$people}/{id}", [PeopleController::class, 'show'])->whereUuid('id');
            });
            Route::middleware('permission:'.$manage)->group(function () use ($people) {
                Route::post("/{$people}", [PeopleController::class, 'store']);
                Route::patch("/{$people}/{id}", [PeopleController::class, 'update'])->whereUuid('id');
            });
        }
        foreach (['owners' => P::OWNERS_MANAGE, 'tenants' => P::TENANTS_MANAGE] as $people => $manage) {
            Route::middleware('permission:'.$manage)->group(function () use ($people) {
                $base = "/{$people}/{id}";
                Route::get("{$base}/portal-access", [PortalAccessController::class, 'show'])->whereUuid('id');
                Route::post("{$base}/portal-invitations", [PortalAccessController::class, 'invite'])
                    ->whereUuid('id')->middleware([RequireVerifiedEmail::class, 'throttle:security']);
                Route::put("{$base}/portal-access/{accountId}", [PortalAccessController::class, 'update'])
                    ->whereUuid('id')->whereUuid('accountId');
            });
        }
        Route::middleware('permission:'.P::TENANTS_MANAGE)->group(function () {
            Route::post('/tenants/{id}/contacts', [PeopleController::class, 'addContact'])->whereUuid('id');
            Route::delete('/tenants/{id}/contacts/{contactId}', [PeopleController::class, 'removeContact'])
                ->whereUuid('id')->whereUuid('contactId');
            Route::post('/applications', [ApplicationController::class, 'store']);
        });
        Route::get('/applications', [ApplicationController::class, 'index'])->middleware('permission:'.P::APPLICATIONS_VIEW);
        Route::post('/applications/{id}/decision', [ApplicationController::class, 'decide'])
            ->whereUuid('id')->middleware('permission:'.P::APPLICATIONS_DECIDE);

        Route::get('/properties/{propertyId}/ownership', [OwnershipController::class, 'show'])
            ->whereUuid('propertyId')->middleware('permission:'.P::OWNERS_VIEW);
        Route::middleware('permission:'.P::OWNERS_MANAGE)->group(function () {
            $base = '/properties/{propertyId}';
            Route::post("{$base}/ownerships", [OwnershipController::class, 'storeOwnership'])->whereUuid('propertyId');
            Route::post("{$base}/agreements", [OwnershipController::class, 'storeAgreement'])->whereUuid('propertyId');
            Route::post("{$base}/head-leases", [OwnershipController::class, 'storeHeadLease'])->whereUuid('propertyId');
            Route::post("{$base}/{type}/{id}/end", [OwnershipController::class, 'end'])
                ->whereUuid('propertyId')->whereIn('type', ['ownerships', 'agreements', 'head-leases'])->whereUuid('id');
            Route::delete("{$base}/{type}/{id}", [OwnershipController::class, 'destroy'])
                ->whereUuid('propertyId')->whereIn('type', ['ownerships', 'agreements', 'head-leases'])->whereUuid('id');
        });

        Route::middleware('permission:'.P::LEASES_VIEW)->group(function () {
            Route::get('/leases', [LeaseController::class, 'index']);
            Route::get('/leases/{id}', [LeaseController::class, 'show'])->whereUuid('id');
            Route::get('/leases/{id}/schedule', [LeaseController::class, 'schedule'])->whereUuid('id');
        });
        Route::middleware('permission:'.P::LEASES_MANAGE)->group(function () {
            Route::post('/leases', [LeaseController::class, 'store']);
            Route::patch('/leases/{id}', [LeaseController::class, 'update'])->whereUuid('id');
            Route::delete('/leases/{id}', [LeaseController::class, 'destroy'])->whereUuid('id');
        });
        Route::middleware('permission:'.P::LEASES_APPROVE)->group(function () {
            foreach (['activate', 'amend', 'terminate', 'renew'] as $step) {
                Route::post("/leases/{id}/{$step}", [LeaseController::class, $step])->whereUuid('id');
            }
        });

        Route::middleware('permission:'.P::LEDGER_VIEW)->group(function () {
            Route::get('/books', [BooksController::class, 'index']);
            Route::get('/bills', [BillController::class, 'index']);
            Route::get('/management-fees', [ManagementFeeController::class, 'index']);
            Route::get('/distributions', [DistributionController::class, 'index']);
            Route::get('/payouts', [PayoutController::class, 'index']);
            Route::get('/bank-statements', [ReconciliationController::class, 'index']);
            Route::get('/bank-statements/{id}', [ReconciliationController::class, 'show'])->whereUuid('id');
            Route::get('/trust-reconciliation', [ReconciliationController::class, 'trust']);
            Route::get('/owner-statement', [OwnerStatementController::class, 'show']);
            Route::get('/books/{id}', [BooksController::class, 'show'])->whereUuid('id');
            Route::get('/books/{id}/journal-entries', [JournalController::class, 'index'])->whereUuid('id');
            Route::get('/books/{id}/periods', [AccountingSettingsController::class, 'periods'])->whereUuid('id');
            Route::get('/books/{id}/tax-codes', [AccountingSettingsController::class, 'taxCodes'])->whereUuid('id');
            Route::get('/exchange-rates', [AccountingSettingsController::class, 'rates']);
        });
        Route::middleware('permission:'.P::LEDGER_MANAGE)->group(function () {
            Route::post('/books', [BooksController::class, 'store']);
            Route::post('/bills', [BillController::class, 'store']);
            Route::post('/bills/{id}/payments', [BillController::class, 'pay'])->whereUuid('id');
            Route::post('/bills/{id}/void', [BillController::class, 'void'])->whereUuid('id');
            Route::post('/management-fees', [ManagementFeeController::class, 'run']);
            Route::post('/management-fees/{id}/reverse', [ManagementFeeController::class, 'reverse'])->whereUuid('id');
            Route::post('/fee-transfers', [ManagementFeeController::class, 'transfer']);
            Route::post('/distributions', [DistributionController::class, 'store']);
            Route::post('/distributions/{id}/approve', [DistributionController::class, 'approve'])->whereUuid('id');
            Route::post('/distributions/{id}/cancel', [DistributionController::class, 'cancel'])->whereUuid('id');
            Route::post('/payouts', [PayoutController::class, 'store']);
            Route::post('/bank-statements', [ReconciliationController::class, 'store']);
            Route::put('/bank-statements/{id}/lines/{lineId}', [ReconciliationController::class, 'match'])->whereUuid('id')->whereUuid('lineId');
            Route::post('/bank-statements/{id}/complete', [ReconciliationController::class, 'complete'])->whereUuid('id');
            Route::post('/revaluations', [RevaluationController::class, 'store']);
            Route::patch('/books/{id}', [BooksController::class, 'update'])->whereUuid('id');
            Route::post('/books/{id}/accounts', [BooksController::class, 'storeAccount'])->whereUuid('id');
            Route::patch('/books/{id}/accounts/{accountId}', [BooksController::class, 'updateAccount'])
                ->whereUuid('id')->whereUuid('accountId');
            Route::put('/books/{id}/mappings', [BooksController::class, 'setMapping'])->whereUuid('id');
            Route::put('/books/{id}/posting-rules', [BooksController::class, 'setRule'])->whereUuid('id');
            Route::post('/books/{id}/journal-entries', [JournalController::class, 'store'])->whereUuid('id');
            Route::post('/books/{id}/journal-entries/{entryId}/reverse', [JournalController::class, 'reverse'])
                ->whereUuid('id')->whereUuid('entryId');
            Route::post('/books/{id}/periods', [AccountingSettingsController::class, 'storeYear'])->whereUuid('id');
            Route::patch('/books/{id}/periods/{periodId}', [AccountingSettingsController::class, 'setPeriod'])
                ->whereUuid('id')->whereUuid('periodId');
            Route::post('/books/{id}/tax-codes', [AccountingSettingsController::class, 'storeTaxCode'])->whereUuid('id');
            Route::post('/books/{id}/tax-codes/{codeId}/rates', [AccountingSettingsController::class, 'storeTaxRate'])
                ->whereUuid('id')->whereUuid('codeId');
            Route::post('/exchange-rates', [AccountingSettingsController::class, 'storeRate']);
        });

        Route::middleware('permission:'.P::INVOICES_VIEW)->group(function () {
            Route::get('/invoices', [BillingController::class, 'index']);
            Route::get('/leases/{id}/balance', [BillingController::class, 'balance'])->whereUuid('id');
            Route::get('/payments', [PaymentController::class, 'index']);
        });
        Route::middleware('permission:'.P::INVOICES_MANAGE)->group(function () {
            Route::post('/invoices', [BillingController::class, 'store']);
            Route::post('/billing-runs', [BillingController::class, 'run']);
            Route::post('/invoices/{id}/credit-notes', [BillingController::class, 'credit'])->whereUuid('id');
            Route::post('/payments', [PaymentController::class, 'store']);
            Route::post('/payments/{id}/reverse', [PaymentController::class, 'reverse'])->whereUuid('id');
            Route::post('/payments/{id}/refunds', [PaymentController::class, 'refund'])->whereUuid('id');
            Route::post('/leases/{id}/deposit-returns', [PaymentController::class, 'returnDeposit'])->whereUuid('id');
        });

        Route::middleware('permission:'.P::INVOICES_VIEW)->get('/checkouts', [CheckoutController::class, 'index']);
        Route::middleware('permission:'.P::INVOICES_MANAGE)->get('/gateway-accounts', [GatewayController::class, 'index']);

        Route::get('/{subject}/{id}/files', [MaintenanceFileController::class, 'index'])
            ->whereIn('subject', ['vendors', 'work-orders', 'inspections'])->whereUuid('id');
        Route::middleware('permission:'.P::MAINTENANCE_VIEW)->group(function () {
            Route::get('/maintenance-summary', MaintenanceSummaryController::class);
            Route::get('/maintenance-requests', [MaintenanceRequestController::class, 'index']);
            Route::get('/work-orders', [WorkOrderController::class, 'index']);
            Route::get('/work-orders/{id}', [WorkOrderController::class, 'show'])->whereUuid('id');
            Route::get('/vendors', [VendorController::class, 'index']);
            Route::get('/vendors/{id}', [VendorController::class, 'show'])->whereUuid('id');
            Route::get('/maintenance-schedules', [ScheduleController::class, 'index']);
        });
        Route::middleware('permission:'.P::MAINTENANCE_WORK)->group(function () {
            Route::post('/maintenance-requests', [MaintenanceRequestController::class, 'store']);
            Route::post('/work-orders/{id}/status', [WorkOrderController::class, 'status'])->whereUuid('id');
        });
        Route::middleware('permission:'.P::MAINTENANCE_MANAGE)->group(function () {
            Route::patch('/maintenance-requests/{id}', [MaintenanceRequestController::class, 'update'])->whereUuid('id');
            Route::get('/maintenance-assignees', [WorkOrderController::class, 'assignees']);
            Route::post('/work-orders', [WorkOrderController::class, 'store']);
            Route::put('/work-orders/{id}/assign', [WorkOrderController::class, 'assign'])->whereUuid('id');
            Route::post('/work-orders/{id}/approve', [WorkOrderController::class, 'approve'])->whereUuid('id');
            Route::post('/work-orders/{id}/review', [WorkOrderController::class, 'review'])->whereUuid('id');
            Route::post('/vendors', [VendorController::class, 'store']);
            Route::patch('/vendors/{id}', [VendorController::class, 'update'])->whereUuid('id');
            Route::post('/maintenance-schedules', [ScheduleController::class, 'store']);
            Route::patch('/maintenance-schedules/{id}', [ScheduleController::class, 'update'])->whereUuid('id');
            Route::post('/maintenance-schedule-runs', [ScheduleController::class, 'run']);
        });
        // Putting a cost in the books needs the right to write to them.
        Route::post('/work-orders/{id}/bill', [WorkOrderController::class, 'bill'])->whereUuid('id')->middleware('permission:'.P::LEDGER_MANAGE);
        Route::middleware('permission:'.P::INSPECTIONS_VIEW)->group(function () {
            Route::get('/inspections', [InspectionController::class, 'index']);
            Route::get('/inspections/{id}', [InspectionController::class, 'show'])->whereUuid('id');
            Route::get('/inspection-templates', [InspectionController::class, 'templates']);
            // The controller allows managers, and staff on inspections assigned to them.
            Route::put('/inspections/{id}/items/{itemId}', [InspectionController::class, 'recordItem'])->whereUuid('id')->whereUuid('itemId');
            Route::post('/inspections/{id}/complete', [InspectionController::class, 'complete'])->whereUuid('id');
        });
        Route::middleware('permission:'.P::INSPECTIONS_MANAGE)->group(function () {
            Route::post('/inspections', [InspectionController::class, 'store']);
            Route::post('/inspection-templates', [InspectionController::class, 'storeTemplate']);
            Route::post('/inspections/{id}/items/{itemId}/work-order', [InspectionController::class, 'repair'])->whereUuid('id')->whereUuid('itemId');
        });

        Route::get('/activity-logs', [StaffController::class, 'activity'])->middleware('permission:'.P::AUDIT_VIEW);
    });
});
