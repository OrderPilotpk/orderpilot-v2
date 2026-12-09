<?php

use App\Http\Controllers\Api\V1\OwnerSubscriptionController;
use App\Http\Controllers\Api\V1\SubscriptionFeatureGrantController;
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
        Route::post('businesses/{business}/feature-grants', [SubscriptionFeatureGrantController::class, 'store'])->whereUuid('business')->middleware('throttle:30,1');
        Route::delete('businesses/{business}/feature-grants/{grant?}', [SubscriptionFeatureGrantController::class, 'destroy'])->whereUuid(['business', 'grant'])->middleware('throttle:30,1');
    });

    // Restaurant owner and manager: the monthly subscription read (state, plan snapshot, flags, AI usage).
    Route::middleware(['tenant', 'business.member', 'business.role:owner,manager'])->get('billing/subscription', [OwnerSubscriptionController::class, 'show']);
});
