<?php

use App\Http\Controllers\Api\V1\OwnerSubscriptionController;
use App\Http\Controllers\Api\V1\SubscriptionFeatureGrantController;
use App\Http\Controllers\Api\V1\SuperAdminSubscriptionControlController;
use App\Http\Middleware\EnsureSubscriptionServicingEnabled;
use App\Http\Middleware\EnsureSuperAdmin;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Monthly billing Phase 3, lifecycle and entitlements (loaded inside the /api/v1 group of routes/api.php)
|--------------------------------------------------------------------------
| No route here creates a subscription or makes a restaurant monthly (Phase 4).
*/
Route::middleware('auth:sanctum')->group(function () {
    // SuperAdmin: complimentary feature grants (reason and expiry required; audited; refused while monthly servicing is off).
    Route::middleware(EnsureSuperAdmin::class)->prefix('superadmin/subscription-billing')->group(function () {
        Route::get('businesses/{business}/feature-grants', [SubscriptionFeatureGrantController::class, 'index'])->whereUuid('business');
        Route::post('businesses/{business}/feature-grants', [SubscriptionFeatureGrantController::class, 'store'])->whereUuid('business')->middleware('throttle:30,1,subscription-lifec-post-businesses-business-featu');
        Route::delete('businesses/{business}/feature-grants/{grant?}', [SubscriptionFeatureGrantController::class, 'destroy'])->whereUuid(['business', 'grant'])->middleware('throttle:30,1,subscription-lifec-delete-businesses-business-fea');

        // Phase 4 SuperAdmin subscription controls (docs/billing/SUBSCRIPTION_ADMIN_API.md). The detail read always works; every mutation needs servicing.
        $gate = EnsureSubscriptionServicingEnabled::class;
        $control = SuperAdminSubscriptionControlController::class;
        Route::prefix('businesses/{business}/subscription')->whereUuid('business')->group(function () use ($gate, $control) {
            Route::get('/', [$control, 'show']);
            Route::get('plan-change/preview', [$control, 'planChangePreview']);
            Route::post('/', [$control, 'assign'])->middleware([$gate, 'throttle:30,1,subscription-lifec-post']);
            Route::post('cancel', [$control, 'cancel'])->middleware([$gate, 'throttle:30,1,subscription-lifec-post-cancel']);
            Route::post('uncancel', [$control, 'uncancel'])->middleware([$gate, 'throttle:30,1,subscription-lifec-post-uncancel']);
            Route::post('complimentary', [$control, 'complimentary'])->middleware([$gate, 'throttle:30,1,subscription-lifec-post-complimentary']);
            Route::post('plan-change', [$control, 'schedulePlanChange'])->middleware([$gate, 'throttle:30,1,subscription-lifec-post-plan-change']);
            Route::delete('plan-change', [$control, 'cancelPlanChange'])->middleware([$gate, 'throttle:30,1,subscription-lifec-delete-plan-change']);
        });
    });

    // Restaurant owner and manager: the monthly subscription read (state, plan snapshot, flags, AI usage).
    Route::middleware(['tenant', 'business.member', 'business.role:owner,manager'])->get('billing/subscription', [OwnerSubscriptionController::class, 'show']);
    Route::middleware(['tenant', 'business.member', 'business.role:owner,manager'])->get('billing/subscription/plan-change/preview', [OwnerSubscriptionController::class, 'planChangePreview'])->middleware('throttle:60,1,owner-plan-change-preview');

    // Restaurant owner: stop (or resume) renewal. Always at the end of the paid period, never immediate, never a refund; refused while servicing is off.
    Route::middleware(['tenant', 'business.member', 'business.role:owner', EnsureSubscriptionServicingEnabled::class])->prefix('billing/subscription')->group(function () {
        Route::post('cancel', [OwnerSubscriptionController::class, 'cancel'])->middleware('throttle:10,1,owner-subscription-cancel');
        Route::post('uncancel', [OwnerSubscriptionController::class, 'uncancel'])->middleware('throttle:10,1,owner-subscription-uncancel');
        // Self-service plan change: scheduled at the next renewal with the owner's recorded acceptance of the shown price; no SuperAdmin approval.
        Route::post('plan-change', [OwnerSubscriptionController::class, 'changePlan'])->middleware('throttle:10,1,owner-plan-change');
        Route::delete('plan-change', [OwnerSubscriptionController::class, 'cancelPlanChange'])->middleware('throttle:10,1,owner-plan-change-withdraw');
    });
});
