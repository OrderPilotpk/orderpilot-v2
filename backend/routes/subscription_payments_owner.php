<?php

use App\Http\Controllers\Api\V1\SubscriptionPayments\OwnerSubscriptionPaymentController;
use App\Http\Middleware\EnsureSubscriptionServicingEnabled;
use Illuminate\Support\Facades\Route;

/*
| Restaurant side of subscription payments, included from routes/api.php inside tenant + member + role:owner,manager under
| /api/v1/billing/subscription. Reads: owner and manager. Submission: owner only, gated by the servicing control.
*/
Route::get('payments', [OwnerSubscriptionPaymentController::class, 'index']);
Route::get('payments/{payment}', [OwnerSubscriptionPaymentController::class, 'show'])->whereUuid('payment');
Route::get('payments/{payment}/proof', [OwnerSubscriptionPaymentController::class, 'proof'])->whereUuid('payment');
Route::post('invoices/{invoice}/payments', [OwnerSubscriptionPaymentController::class, 'submit'])->whereUuid('invoice')
    ->middleware(['business.role:owner', 'throttle:20,1,owner-submit-subscription-payment', EnsureSubscriptionServicingEnabled::class]);

// Phase 6: the language of the restaurant's subscription e-mails (English or Urdu). Not gated by the servicing control: it only stores a preference.
Route::get('notice-language', [\App\Http\Controllers\Api\V1\SubscriptionPayments\SubscriptionNoticeLanguageController::class, 'show']);
Route::put('notice-language', [\App\Http\Controllers\Api\V1\SubscriptionPayments\SubscriptionNoticeLanguageController::class, 'update'])->middleware(['business.role:owner', 'throttle:20,1,notice-language']);

// Phase 7: which published plans unlock a locked feature, and the owner's request to move to one (decided by a SuperAdmin; no money or access effect).
Route::get('recommendations', [\App\Http\Controllers\Api\V1\SubscriptionPayments\UpgradeRequestController::class, 'recommendations']);
Route::get('upgrade-requests', [\App\Http\Controllers\Api\V1\SubscriptionPayments\UpgradeRequestController::class, 'index']);
Route::post('upgrade-requests', [\App\Http\Controllers\Api\V1\SubscriptionPayments\UpgradeRequestController::class, 'store'])->middleware(['business.role:owner', 'throttle:20,1,owner-upgrade-request', EnsureSubscriptionServicingEnabled::class]);
Route::delete('upgrade-requests/{id}', [\App\Http\Controllers\Api\V1\SubscriptionPayments\UpgradeRequestController::class, 'withdraw'])->whereUuid('id')->middleware(['business.role:owner', 'throttle:20,1,owner-upgrade-withdraw', EnsureSubscriptionServicingEnabled::class]);
