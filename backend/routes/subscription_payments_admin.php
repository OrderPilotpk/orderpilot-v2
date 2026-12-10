<?php

use App\Http\Controllers\Api\V1\SubscriptionPayments\SuperAdminSubscriptionPaymentController;
use App\Http\Controllers\Api\V1\SubscriptionPayments\SuperAdminSubscriptionReconciliationController;
use App\Http\Middleware\EnsureSubscriptionServicingEnabled;
use Illuminate\Support\Facades\Route;

/*
| SuperAdmin (EnsureSuperAdmin + 2FA) subscription payments, included from routes/api.php under /api/v1/superadmin/subscription-billing.
| Every mutation is gated by the servicing control; reads always work.
*/
$gate = EnsureSubscriptionServicingEnabled::class;

Route::get('status', \App\Http\Controllers\Api\V1\SubscriptionPayments\SuperAdminSubscriptionBillingStatusController::class);
Route::get('payments', [SuperAdminSubscriptionPaymentController::class, 'index']);
Route::get('payments/{payment}', [SuperAdminSubscriptionPaymentController::class, 'show'])->whereUuid('payment');
Route::get('payments/{payment}/proof', [SuperAdminSubscriptionPaymentController::class, 'proof'])->whereUuid('payment');
Route::post('payments/{payment}/verify', [SuperAdminSubscriptionPaymentController::class, 'verify'])->whereUuid('payment')->middleware([$gate, 'throttle:60,1,subscription-payme-post-payments-payment-verify']);
Route::post('payments/{payment}/reject', [SuperAdminSubscriptionPaymentController::class, 'reject'])->whereUuid('payment')->middleware([$gate, 'throttle:60,1,subscription-payme-post-payments-payment-reject']);
Route::post('payments/{payment}/reverse', [SuperAdminSubscriptionPaymentController::class, 'reverse'])->whereUuid('payment')->middleware([$gate, 'throttle:30,1,subscription-payme-post-payments-payment-reverse']);
Route::post('invoices/{invoice}/payments', [SuperAdminSubscriptionPaymentController::class, 'submitOnBehalf'])->whereUuid('invoice')->middleware([$gate, 'throttle:30,1,subscription-payme-post-invoices-invoice-payments']);

Route::get('exceptions', [SuperAdminSubscriptionReconciliationController::class, 'index']);
Route::post('exceptions', [SuperAdminSubscriptionReconciliationController::class, 'store'])->middleware([$gate, 'throttle:30,1,subscription-payme-post-exceptions']);
Route::get('exceptions/{exception}', [SuperAdminSubscriptionReconciliationController::class, 'show'])->whereUuid('exception');
Route::post('exceptions/{exception}/resolve', [SuperAdminSubscriptionReconciliationController::class, 'resolve'])->whereUuid('exception')->middleware([$gate, 'throttle:30,1,subscription-payme-post-exceptions-exception-reso']);
Route::post('exceptions/{exception}/confirm-refund', [SuperAdminSubscriptionReconciliationController::class, 'confirmRefund'])->whereUuid('exception')->middleware([$gate, 'throttle:30,1,subscription-payme-post-exceptions-exception-conf']);

Route::get('refunds', [SuperAdminSubscriptionReconciliationController::class, 'refunds']);
Route::get('refunds/{refund}', [SuperAdminSubscriptionReconciliationController::class, 'refund'])->whereUuid('refund');

// Phase 7: restaurants' upgrade requests. Approving one schedules the existing plan change; rejecting records why.
Route::get('upgrade-requests', [\App\Http\Controllers\Api\V1\SubscriptionPayments\AdminUpgradeRequestController::class, 'index']);
Route::post('upgrade-requests/{id}/approve', [\App\Http\Controllers\Api\V1\SubscriptionPayments\AdminUpgradeRequestController::class, 'approve'])->whereUuid('id')->middleware([$gate, 'throttle:30,1,subscription-payme-post-upgrade-requests-approve']);
Route::post('upgrade-requests/{id}/reject', [\App\Http\Controllers\Api\V1\SubscriptionPayments\AdminUpgradeRequestController::class, 'reject'])->whereUuid('id')->middleware([$gate, 'throttle:60,1,subscription-payme-post-upgrade-requests-reject']);
