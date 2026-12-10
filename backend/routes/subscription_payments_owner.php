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
