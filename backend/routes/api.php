<?php

use App\Http\Controllers\Api\Internal\WhatsAppEventWebhookController;
use App\Http\Controllers\Api\V1\AiBillingController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CommercialBillingAdminController;
use App\Http\Controllers\Api\V1\CommercialBillingController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\BusinessWalletAdminController;
use App\Http\Controllers\Api\V1\WalletTopUpAdminController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\EntitlementAdminController;
use App\Http\Controllers\Api\V1\EntitlementController;
use App\Http\Controllers\Api\V1\KnowledgeController;
use App\Http\Controllers\Api\V1\KdsController;
use App\Http\Controllers\Api\V1\KitchenStationController;
use App\Http\Controllers\Api\V1\BusinessLogoController;
use App\Http\Controllers\Api\V1\MenuDealImageController;
use App\Http\Controllers\Api\V1\MenuFlyerController;
use App\Http\Controllers\Api\V1\MenuImageImportController;
use App\Http\Controllers\Api\V1\MenuItemImageController;
use App\Http\Controllers\Api\V1\MetaConnectController;
use App\Http\Controllers\Api\V1\MetaWebhookController;
use App\Http\Controllers\Api\V1\PrepaidAdminController;
use App\Http\Controllers\Api\V1\RestaurantDealController;
use App\Http\Controllers\Api\V1\SuperAdminNotificationController;
use App\Http\Controllers\Api\V1\RestaurantKitchenController;
use App\Http\Controllers\Api\V1\RestaurantMenuController;
use App\Http\Controllers\Api\V1\RestaurantOrderController;
use App\Http\Controllers\Api\V1\RestaurantOrderChangeRequestController;
use App\Http\Controllers\Api\V1\RestaurantTableServiceRequestController;
use App\Http\Controllers\Api\V1\RestaurantTableSettlementController;
use App\Http\Controllers\Api\V1\StorefrontController;
use App\Http\Controllers\Api\V1\CommercialAccessAdminController;
use App\Http\Controllers\Api\V1\CommercialAccessController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\SuperAdminController;
use App\Http\Controllers\Api\V1\WhatsAppConnectionController;
use App\Http\Controllers\Api\V1\WhatsAppUsageAdminController;
use App\Http\Controllers\Api\V1\WhatsAppUsageController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use App\Http\Middleware\EnsureStorefrontTrialActive;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\RejectOversizedPublicOrderRequest;
use App\Http\Middleware\ThrottlePublicOrderTracking;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - OrderPilot V1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // Public Meta WhatsApp Cloud API Webhooks
    // Meta sends from a small pool of addresses and in bursts: the limits are high, but not unlimited.
    Route::get('whatsapp/meta-webhook', [MetaWebhookController::class, 'verify'])->middleware('throttle:60,1');
    Route::post('whatsapp/meta-webhook', [MetaWebhookController::class, 'handle'])->middleware('throttle:1200,1');

    // Brevo's transactional e-mail webhook (bounces, blocks, spam complaints, unsubscribes). Answers 404 until BREVO_WEBHOOK_SECRET is set.
    Route::match(['get', 'post'], 'email/unsubscribe', [\App\Http\Controllers\Api\V1\EmailPreferenceController::class, 'unsubscribe'])->middleware(['signed', 'throttle:60,1,match-email-unsubscribe'])->name('email.unsubscribe');
    Route::post('webhooks/brevo', [\App\Http\Controllers\Api\V1\BrevoWebhookController::class, 'handle'])->middleware('throttle:600,1');

    // Monthly billing Phase 2: the published public plans (read-only; revision ETag; not wired into signup or any site yet).
    Route::get('public/subscription-plans', [\App\Http\Controllers\Api\V1\PublicSubscriptionPlanController::class, 'index'])->middleware('throttle:60,1,get-public-subscription-plans');

    // Monthly onboarding (Phase 4): the public switch the sign-up page reads. false everywhere until the rollout control is turned on.
    Route::get('public/onboarding-config', [\App\Http\Controllers\Api\V1\MonthlyOnboardingController::class, 'config'])->middleware('throttle:60,1,get-public-onboarding-config');

    // Sign-up step checks (email, WhatsApp number already registered): own per-address limit, so it never uses up the login quota.
    Route::post('auth/signup/availability', [AuthController::class, 'signupAvailability'])->middleware('throttle:10,1,post-signup-availability');

    // Public Authentication
    Route::prefix('auth')->middleware('throttle:10,1')->group(function () {
        Route::post('signup', [AuthController::class, 'signup']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('pending-terms', [AuthController::class, 'pendingTerms']);
        Route::post('pending-terms/accept', [AuthController::class, 'acceptPendingTerms'])->middleware('throttle:5,1,post-pending-terms-accept');
        Route::post('2fa/verify', [AuthController::class, 'verifyTwoFactor']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('reset-password', [AuthController::class, 'resetPassword']);
        Route::post('email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])->name('verification.verify');
        Route::post('email/resend', [AuthController::class, 'resendVerificationEmail'])->name('verification.resend');
    });

    Route::post('kds/pair', [KdsController::class, 'pair'])->middleware('throttle:10,1');
    Route::middleware('kds.station')->prefix('kds')->group(function () {
        Route::get('session', [KdsController::class, 'session']);
        Route::get('orders', [KdsController::class, 'orders']);
        Route::post('orders/{id}/start-preparing', [KdsController::class, 'startPreparing']);
        Route::post('orders/{id}/mark-ready', [KdsController::class, 'markReady']);
    });

    // A dish's picture (public: the web menu and table QR menu show it). The address carries ?v=, so it is cached for a year.
    Route::get('media/menu-items/{id}', [MenuItemImageController::class, 'show'])->middleware('throttle:1200,1');
    Route::get('media/menu-deals/{id}', [MenuDealImageController::class, 'show'])->middleware('throttle:1200,1');
    // A restaurant's logo (public: the dashboard, the web menu and the browser tab icon show it).
    Route::get('media/business-logos/{id}', [BusinessLogoController::class, 'show'])->middleware('throttle:1200,1');
    // A slider banner of a restaurant's storefront (public).
    Route::get('media/website-banners/{businessId}/{id}', [\App\Http\Controllers\Api\V1\WebsiteBannerController::class, 'show'])->middleware('throttle:1200,1');

    // Public Customer Storefront
    Route::prefix('storefront')->group(function () {
        // Public pages: generous (phones on one mobile network share an address), but a flood is stopped. Menu reads, quotes and
        // orders use named limiters counted per restaurant and address (AppServiceProvider), so browsing never uses the order budget.
        Route::get('resolve', [StorefrontController::class, 'resolveHost'])->middleware('throttle:120,1,storefront-resolve');

        // The web menu and table QR ordering stop working once the restaurant's free trial has ended.
        Route::middleware(EnsureStorefrontTrialActive::class)->group(function () {
            Route::get('{slug}/menu', [StorefrontController::class, 'menu'])->middleware('throttle:storefront-menu');
            Route::get('{slug}/table/validate', [StorefrontController::class, 'validateTableToken'])->middleware('throttle:60,1');
            Route::post('{slug}/table/session/resolve', [StorefrontController::class, 'resolveTableSession'])->middleware('throttle:30,1');
            Route::get('{slug}/table/session', [StorefrontController::class, 'tableSessionHub'])->middleware('throttle:table-session-hub');
            Route::post('{slug}/table/session/requests', [StorefrontController::class, 'createTableServiceRequest'])->middleware('throttle:20,1');
            Route::post('{slug}/table/session/order-requests', [StorefrontController::class, 'createOrderChangeRequest'])->middleware('throttle:20,1');
            Route::post('{slug}/orders', [StorefrontController::class, 'placeOrder'])
                ->middleware([RejectOversizedPublicOrderRequest::class, 'throttle:storefront-order']);
            Route::post('{slug}/web-orders', [StorefrontController::class, 'placeWebOrder'])
                ->middleware([RejectOversizedPublicOrderRequest::class, 'throttle:storefront-order']);
            Route::post('{slug}/delivery-quote', [StorefrontController::class, 'deliveryQuote'])
                ->middleware('throttle:storefront-quote');
        });
        Route::get('orders/{orderId}/status', [StorefrontController::class, 'orderStatus'])
            ->middleware(ThrottlePublicOrderTracking::class);
        // The customer sends the payment receipt for their own web order (authorised by the order's tracking token).
        Route::post('orders/{orderId}/payment-receipt', [StorefrontController::class, 'submitPaymentReceipt'])
            ->middleware(['throttle:payment-receipt', 'throttle:payment-receipt-ip']);
    });

    // Authenticated Routes
    Route::middleware('auth:sanctum')->group(function () {

        // User profile & logout
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::patch('auth/me', [AuthController::class, 'updateProfile']);
        Route::get('auth/me/email-preferences', [\App\Http\Controllers\Api\V1\EmailPreferenceController::class, 'show']);
        Route::put('auth/me/email-preferences', [\App\Http\Controllers\Api\V1\EmailPreferenceController::class, 'update']);
        Route::post('auth/2fa/setup', [AuthController::class, 'twoFactorSetup']);
        Route::post('auth/2fa/enable', [AuthController::class, 'twoFactorEnable']);

        // Super Admin Platform Routes (requires superadmin flag)
        Route::middleware(EnsureSuperAdmin::class)->prefix('superadmin')->group(function () {
            // Monthly subscription payments, exceptions and refunds (Phase 3, W3). EnsureSuperAdmin already enforces 2FA.
            Route::prefix('subscription-billing')->group(base_path('routes/subscription_payments_admin.php'));
            Route::get('overview', [SuperAdminController::class, 'overview']);
            Route::get('notifications', [SuperAdminNotificationController::class, 'index']);
            Route::get('email-log', [\App\Http\Controllers\Api\V1\EmailLogAdminController::class, 'index']);
            Route::get('businesses', [SuperAdminController::class, 'businesses']);
            Route::post('businesses', [SuperAdminController::class, 'storeBusiness']);
            Route::get('businesses/{id}', [SuperAdminController::class, 'showBusiness']);
            Route::get('businesses/{id}/approval-context', [\App\Http\Controllers\Api\V1\MonthlyOnboardingController::class, 'approvalContext'])->whereUuid('id');
            Route::post('businesses/{id}/approve', [SuperAdminController::class, 'approveBusiness']);
            Route::post('businesses/{id}/reject', [SuperAdminController::class, 'rejectBusiness']);
            Route::post('businesses/{id}/toggle-status', [SuperAdminController::class, 'toggleBusinessStatus']);
            Route::post('businesses/{id}/toggle-ai', [SuperAdminController::class, 'toggleBusinessAi']);
            Route::delete('businesses/{id}', [SuperAdminController::class, 'destroyBusiness']);
            Route::post('businesses/{id}/restore', [SuperAdminController::class, 'restoreBusiness']);
            Route::delete('businesses/{id}/purge', [SuperAdminController::class, 'purgeBusiness'])->middleware('throttle:10,1,delete-businesses-id-purge');
            Route::post('businesses/{id}/anonymise', [SuperAdminController::class, 'anonymiseBusiness'])->middleware('throttle:10,1,post-businesses-id-anonymise');
            Route::post('businesses/{id}/impersonate', [SuperAdminController::class, 'impersonateToken']);
            Route::post('businesses/{id}/whatsapp/disconnect', [SuperAdminController::class, 'disconnectWhatsApp']);
            Route::post('businesses/{id}/whatsapp/reconnect', [SuperAdminController::class, 'reconnectWhatsApp']);
            Route::post('businesses/{id}/whatsapp/generate-qr', [SuperAdminController::class, 'generateQrWhatsApp']);
            Route::get('system-health', [SuperAdminController::class, 'systemHealth']);
            Route::get('bot-health', [SuperAdminController::class, 'botHealth']);
            Route::get('business-issues', [\App\Http\Controllers\Api\V1\BusinessIssueController::class, 'index']);
            Route::post('business-issues/{incident}/resolve', [\App\Http\Controllers\Api\V1\BusinessIssueController::class, 'resolve'])->whereUuid('incident');
            Route::get('gateway-sessions', [SuperAdminController::class, 'gatewaySessions']);
            Route::get('ai-usage', [SuperAdminController::class, 'aiUsageStats']);
            Route::get('ai-quality-evaluation', [SuperAdminController::class, 'aiQualityEvaluation']);
            Route::get('activity', [SuperAdminController::class, 'activityLogs']);
            Route::post('businesses/{id}/features', [SuperAdminController::class, 'updateFeatureOverride']);
            Route::get('users', [SuperAdminController::class, 'users']);
            Route::post('users/send-password-reset', [SuperAdminController::class, 'sendUserPasswordReset']);
            Route::get('plans', [SuperAdminController::class, 'plans']);
            Route::patch('plans/{id}', [SuperAdminController::class, 'updatePlan']);
            Route::post('businesses/{id}/assign-plan', [SuperAdminController::class, 'assignPlan']);
            Route::get('settings', [SuperAdminController::class, 'settings']);
            Route::post('settings', [SuperAdminController::class, 'updateSettings']);

            // Monthly billing Phase 3 (invoices): platform-wide invoice reads; void and reactivation need COMMERCIAL_MONTHLY_SERVICING_ENABLED.
            Route::prefix('subscription-billing')->group(function () {
                Route::get('invoices', [\App\Http\Controllers\Api\V1\SuperAdminSubscriptionInvoiceController::class, 'index']);
                Route::get('invoices/{invoice}', [\App\Http\Controllers\Api\V1\SuperAdminSubscriptionInvoiceController::class, 'show'])->whereUuid('invoice');
                Route::get('invoices/{invoice}/pdf', [\App\Http\Controllers\Api\V1\SuperAdminSubscriptionInvoiceController::class, 'pdf'])->whereUuid('invoice');
                Route::post('invoices/{invoice}/void', [\App\Http\Controllers\Api\V1\SuperAdminSubscriptionInvoiceController::class, 'void'])->whereUuid('invoice')->middleware('throttle:30,1,post-invoices-invoice-void');
                Route::post('businesses/{business}/reactivation-invoice', [\App\Http\Controllers\Api\V1\SuperAdminSubscriptionInvoiceController::class, 'reactivation'])->whereUuid('business')->middleware('throttle:30,1,post-businesses-business-reactivation-invoice');
            });

            // Monthly billing Phase 4: billing-model transitions PAYG <-> monthly (SuperAdmin only; mutations need COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED, reads always work).
            Route::prefix('billing-model')->group(function () {
                $c = \App\Http\Controllers\Api\V1\SuperAdminBillingModelController::class;
                Route::get('transitions', [$c, 'index']);
                Route::get('businesses/{business}/readiness', [$c, 'readiness'])->whereUuid('business');
                Route::get('businesses/{business}/history', [$c, 'history'])->whereUuid('business');
                Route::post('businesses/{business}/switch', [$c, 'switch'])->whereUuid('business')->middleware('throttle:20,1,billing-model-switch');
                Route::post('businesses/{business}/transitions', [$c, 'schedule'])->whereUuid('business')->middleware('throttle:20,1,post-businesses-business-transitions');
                Route::post('transitions/{transition}/cancel', [$c, 'cancel'])->whereUuid('transition')->middleware('throttle:30,1,post-transitions-transition-cancel');
                Route::post('transitions/{transition}/reschedule', [$c, 'reschedule'])->whereUuid('transition')->middleware('throttle:20,1,post-transitions-transition-reschedule');
                Route::post('transitions/{transition}/retry', [$c, 'retry'])->whereUuid('transition')->middleware('throttle:20,1,post-transitions-transition-retry');
            });

            // Commercial Billing is separate from internal AI & Platform Costs.
            Route::prefix('commercial-billing')->group(function () {
                // Monthly billing Phase 2: plan catalog, plans and immutable versions (SuperAdmin; no subscriptions, payments or invoices).
                Route::get('plan-catalog', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'catalog']);
                Route::get('subscription-plans', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'index']);
                Route::post('subscription-plans', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'store'])->middleware('throttle:30,1,post-subscription-plans');
                Route::get('subscription-plans/{plan}', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'show'])->whereUuid('plan');
                Route::patch('subscription-plans/{plan}', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'update'])->whereUuid('plan')->middleware('throttle:60,1,patch-subscription-plans-plan');
                Route::delete('subscription-plans/{plan}', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'destroy'])->whereUuid('plan')->middleware('throttle:30,1,delete-subscription-plans-plan');
                Route::put('subscription-plans/{plan}/draft', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'saveDraft'])->whereUuid('plan')->middleware('throttle:60,1,put-subscription-plans-plan-draft');
                Route::post('subscription-plans/{plan}/publish', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'publish'])->whereUuid('plan')->middleware('throttle:30,1,post-subscription-plans-plan-publish');
                Route::post('subscription-plans/{plan}/archive', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'archive'])->whereUuid('plan')->middleware('throttle:30,1,post-subscription-plans-plan-archive');
                Route::post('subscription-plans/{plan}/restore', [\App\Http\Controllers\Api\V1\SubscriptionPlanAdminController::class, 'restore'])->whereUuid('plan')->middleware('throttle:30,1,post-subscription-plans-plan-restore');
                Route::get('setup/policy', [CommercialBillingAdminController::class, 'getPlatformPolicy']);
                Route::patch('setup/policy', [CommercialBillingAdminController::class, 'updatePlatformPolicy']);
                Route::get('setup/receiving-accounts', [CommercialBillingAdminController::class, 'receivingAccounts']);
                Route::post('setup/receiving-accounts', [CommercialBillingAdminController::class, 'createReceivingAccount']);
                Route::patch('setup/receiving-accounts/{account}', [CommercialBillingAdminController::class, 'updateReceivingAccount'])->whereUuid('account');
                Route::get('setup/audit', [CommercialBillingAdminController::class, 'setupAudit']);
                Route::get('setup/payg-pricing', [CommercialBillingAdminController::class, 'getPaygPricing']);
                Route::patch('setup/payg-pricing', [CommercialBillingAdminController::class, 'updatePaygPricing']);
                Route::post('setup/payg-pricing/impact', [CommercialBillingAdminController::class, 'previewPaygPricingImpact']);
                Route::get('overview', [CommercialBillingAdminController::class, 'overview']);
                // Phase 4: per-restaurant contribution after estimated AI provider cost, and provider invoices (SuperAdmin only).
                Route::get('contribution', [\App\Http\Controllers\Api\V1\RestaurantContributionAdminController::class, 'index']);
                Route::get('contribution/businesses/{business}', [\App\Http\Controllers\Api\V1\RestaurantContributionAdminController::class, 'show'])->whereUuid('business');
                Route::get('ai-provider-invoices', [\App\Http\Controllers\Api\V1\RestaurantContributionAdminController::class, 'invoices']);
                Route::post('ai-provider-invoices', [\App\Http\Controllers\Api\V1\RestaurantContributionAdminController::class, 'recordInvoice'])->middleware('throttle:30,1,post-ai-provider-invoices');
                // Phase 5: WhatsApp usage, who Meta bills per number, and Meta rate cards (SuperAdmin only; nothing is charged).
                Route::get('whatsapp-usage', [WhatsAppUsageAdminController::class, 'index']);
                Route::get('whatsapp-usage/businesses/{business}', [WhatsAppUsageAdminController::class, 'show'])->whereUuid('business');
                Route::get('businesses/{business}/whatsapp-numbers/{phoneNumberId}/billing-owner', [WhatsAppUsageAdminController::class, 'owners'])->whereUuid('business');
                Route::post('businesses/{business}/whatsapp-numbers/{phoneNumberId}/billing-owner', [WhatsAppUsageAdminController::class, 'setOwner'])->whereUuid('business')->middleware('throttle:30,1,post-businesses-business-whatsapp-numbers-phonen');
                Route::get('whatsapp-rates', [WhatsAppUsageAdminController::class, 'rates']);
                Route::post('whatsapp-rates', [WhatsAppUsageAdminController::class, 'recordRate'])->middleware('throttle:60,1,whatsapp-rate-record');
                // Phase 6: read-only entitlements and add-on catalog (no catalog writes or sales are exposed).
                Route::get('businesses/{business}/entitlements', [EntitlementAdminController::class, 'show'])->whereUuid('business');
                Route::get('addon-catalog', [EntitlementAdminController::class, 'catalog']);
                // Phase 9: read-only PAYG cohort views for SuperAdmin (mutations stay in their existing, audited endpoints).
                Route::get('prepaid/overview', [PrepaidAdminController::class, 'overview']);
                Route::get('prepaid/restaurants', [PrepaidAdminController::class, 'restaurants']);
                Route::get('prepaid/config', [PrepaidAdminController::class, 'config']);
                Route::get('businesses/{business}/prepaid-detail', [PrepaidAdminController::class, 'detail'])->whereUuid('business');
                // Phase 7: commercial access lifecycle and finance incidents (SuperAdmin; resolving an incident moves no money).
                Route::get('businesses/{business}/access-lifecycle', [CommercialAccessAdminController::class, 'show'])->whereUuid('business');
                Route::get('finance-incidents', [CommercialAccessAdminController::class, 'incidents']);
                Route::post('finance-incidents/{incident}/acknowledge', [CommercialAccessAdminController::class, 'acknowledge'])->whereUuid('incident')->middleware('throttle:30,1,post-finance-incidents-incident-acknowledge');
                Route::post('finance-incidents/{incident}/resolve', [CommercialAccessAdminController::class, 'resolve'])->whereUuid('incident')->middleware('throttle:30,1,post-finance-incidents-incident-resolve');
                Route::get('businesses', [CommercialBillingAdminController::class, 'businesses']);
                Route::get('statements', [CommercialBillingAdminController::class, 'allStatements']);
                Route::get('payments', [CommercialBillingAdminController::class, 'payments']);
                Route::get('payments/{payment}', [CommercialBillingAdminController::class, 'payment'])->whereUuid('payment');
                Route::get('payments/{payment}/proof', [CommercialBillingAdminController::class, 'paymentProof'])->whereUuid('payment');
                Route::post('payments/{payment}/verify', [CommercialBillingAdminController::class, 'verifyPayment'])->whereUuid('payment');
                Route::post('payments/{payment}/reject', [CommercialBillingAdminController::class, 'rejectPayment'])->whereUuid('payment');
                Route::post('payments/{payment}/reverse', [CommercialBillingAdminController::class, 'reversePayment'])->whereUuid('payment');

                // Prepaid wallet top-ups (separate from statement payments).
                Route::get('wallet-topups', [WalletTopUpAdminController::class, 'index']);
                Route::get('wallet-topups/{topUp}', [WalletTopUpAdminController::class, 'show'])->whereUuid('topUp');
                Route::get('wallet-topups/{topUp}/proof', [WalletTopUpAdminController::class, 'proof'])->whereUuid('topUp');
                Route::post('wallet-topups/{topUp}/verify', [WalletTopUpAdminController::class, 'verify'])->whereUuid('topUp');
                Route::post('wallet-topups/{topUp}/reject', [WalletTopUpAdminController::class, 'reject'])->whereUuid('topUp');
                Route::post('wallet-topups/{topUp}/reverse', [WalletTopUpAdminController::class, 'reverse'])->whereUuid('topUp');
                Route::get('businesses/{business}', [CommercialBillingAdminController::class, 'business']);
                Route::get('businesses/{business}/wallet', [BusinessWalletAdminController::class, 'show']);
                Route::get('businesses/{business}/wallet/transactions', [BusinessWalletAdminController::class, 'transactions']);
                Route::get('businesses/{business}/wallet/summary', [BusinessWalletAdminController::class, 'summary']);
                // Full refund of one order's wallet commission (SuperAdmin only, D6).
                Route::post('businesses/{business}/orders/{order}/commission-refund', [CommercialBillingAdminController::class, 'refundOrderCommission'])->whereUuid('order')->middleware('throttle:30,1,post-businesses-business-orders-order-commission');
                Route::patch('businesses/{business}/billing-status', [CommercialBillingAdminController::class, 'updateStatus']);
                Route::get('businesses/{business}/account-limit', [CommercialBillingAdminController::class, 'accountLimit']);
                Route::patch('businesses/{business}/account-limit', [CommercialBillingAdminController::class, 'updateAccountLimit']);
                Route::patch('businesses/{business}/restriction', [CommercialBillingAdminController::class, 'updateRestriction']);
                Route::get('businesses/{business}/pricing-versions', [CommercialBillingAdminController::class, 'pricing']);
                Route::post('businesses/{business}/pricing-versions', [CommercialBillingAdminController::class, 'createPricing']);
                Route::post('businesses/{business}/pricing-versions/supersede', [CommercialBillingAdminController::class, 'supersedePricing']);
                Route::get('businesses/{business}/orders', [CommercialBillingAdminController::class, 'orders']);
                Route::get('businesses/{business}/orders/{entry}', [CommercialBillingAdminController::class, 'order']);
                Route::get('businesses/{business}/statements', [CommercialBillingAdminController::class, 'statements']);
                Route::post('businesses/{business}/statements', [CommercialBillingAdminController::class, 'generateStatement']);
                Route::get('businesses/{business}/statements/{statement}', [CommercialBillingAdminController::class, 'statement']);
                Route::get('businesses/{business}/statements/{statement}/pdf', [CommercialBillingAdminController::class, 'statementPdf'])->whereUuid('statement');
                Route::post('businesses/{business}/statements/{statement}/finalize', [CommercialBillingAdminController::class, 'finalize']);
                Route::get('businesses/{business}/adjustments', [CommercialBillingAdminController::class, 'adjustments']);
                Route::post('businesses/{business}/adjustments', [CommercialBillingAdminController::class, 'addAdjustment']);
                Route::post('businesses/{business}/adjustments/{adjustment}/reverse', [CommercialBillingAdminController::class, 'reverseAdjustment']);
                Route::post('businesses/{business}/statements/{statement}/collections', [CommercialBillingAdminController::class, 'collections']);
                Route::post('businesses/{business}/collections/{collection}/reverse', [CommercialBillingAdminController::class, 'reverseCollection']);
                Route::get('businesses/{business}/audit', [CommercialBillingAdminController::class, 'audit']);
                Route::get('businesses/{business}/reminders', [CommercialBillingAdminController::class, 'reminders']);
            });

            // AI usage and billing administration
            Route::prefix('ai')->group(function () {
                Route::get('overview', [AiBillingController::class, 'adminOverview']);
                Route::get('businesses', [AiBillingController::class, 'adminBusinesses']);
                Route::get('diagnostics', [AiBillingController::class, 'adminDiagnostics']);
                Route::get('models', [AiBillingController::class, 'adminModels']);
                Route::post('models/discover', [AiBillingController::class, 'adminDiscoverModels']);
                Route::patch('models/{model}/default', [AiBillingController::class, 'adminSetDefaultModel']);
                Route::get('managed-credential', [AiBillingController::class, 'managedCredentialStatus']);
                Route::post('managed-credential/test', [AiBillingController::class, 'testManagedCredential'])->middleware('throttle:5,1,post-managed-credential-test');
                Route::get('settings/managed-fee', [AiBillingController::class, 'adminFee']);
                Route::patch('settings/managed-fee', [AiBillingController::class, 'adminFee']);
                Route::get('fx', [AiBillingController::class, 'adminFx']);
                Route::get('statements', [AiBillingController::class, 'adminStatements']);
                Route::get('statements/{statement}', [AiBillingController::class, 'adminStatement']);
            });
            Route::get('businesses/{business}/ai/usage', [AiBillingController::class, 'adminBusinessUsage']);
            Route::patch('businesses/{business}/ai/provider', [AiBillingController::class, 'adminUpdateProvider']);
            Route::patch('businesses/{business}/ai/billing', [AiBillingController::class, 'adminUpdateBilling']);
            Route::put('businesses/{business}/ai/credential', [AiBillingController::class, 'adminCredential']);
            Route::delete('businesses/{business}/ai/credential', [AiBillingController::class, 'adminRemoveCredential']);
            Route::post('businesses/{business}/ai/credential/test', [AiBillingController::class, 'adminVerifyCredential'])->middleware('throttle:5,1,post-businesses-business-ai-credential-test');
            Route::post('businesses/{business}/ai/budget-entries', [AiBillingController::class, 'adminBudget']);
            Route::post('businesses/{business}/ai/statements/{statement}/collections', [AiBillingController::class, 'adminRecordCollection']);
            Route::post('businesses/{business}/ai/statements/{statement}/collections/{collection}/reverse', [AiBillingController::class, 'adminReverseCollection']);
            Route::post('businesses/{business}/ai/statements/{statement}/waive', [AiBillingController::class, 'adminWaive']);
            Route::post('businesses/{business}/ai/statements/{statement}/void', [AiBillingController::class, 'adminVoid']);
        });

        // Tenant-Scoped Workspace Routes
        Route::middleware(['tenant', 'business.member'])->group(function () {

            // Restaurant commercial Billing & Usage reads plus payment submission.
            Route::middleware('business.role:owner,manager')->prefix('billing')->group(function () {
                Route::get('receiving-accounts', [CommercialBillingController::class, 'receivingAccounts']);
                Route::get('overview', [CommercialBillingController::class, 'overview']);
                Route::get('reminders', [CommercialBillingController::class, 'reminders']);
                // B2: the restaurant's in-app PAYG billing notices (read-only; empty while COMMERCIAL_PAYG_NOTIFICATIONS_MODE is not on).
                Route::get('notifications', [\App\Http\Controllers\Api\V1\PaygNotificationController::class, 'index']);
                Route::get('orders', [CommercialBillingController::class, 'orders']);
                // Phase 5: the restaurant's own WhatsApp usage and estimated Meta charges (never charged to the wallet).
                Route::get('whatsapp-usage', [WhatsAppUsageController::class, 'show']);
                // Phase 6: canonical feature entitlements and add-ons (purchases refused while COMMERCIAL_ADDON_PURCHASES_ENABLED is off).
                // Phase 7: the restaurant's commercial access (healthy / grace / paused); readable in every state.
                Route::get('access', [CommercialAccessController::class, 'show']);
                // Phase 8: one read-only snapshot for the PAYG billing screen (trial, wallet, AI orders, access, entitlements, add-ons).
                Route::get('summary', [\App\Http\Controllers\Api\V1\BillingSummaryController::class, 'show']);
                Route::get('entitlements', [EntitlementController::class, 'index']);
                Route::get('addons', [EntitlementController::class, 'addons']);
                Route::post('addons/{sku}/purchase', [EntitlementController::class, 'purchase'])->middleware(['business.role:owner', 'throttle:10,1,addon-purchase']);
                Route::get('orders/{order}', [CommercialBillingController::class, 'order'])->whereUuid('order');
                Route::get('statements', [CommercialBillingController::class, 'statements']);
                Route::get('statements/{statement}', [CommercialBillingController::class, 'statement'])->whereUuid('statement');
                Route::get('statements/{statement}/pdf', [CommercialBillingController::class, 'statementPdf'])->whereUuid('statement');
                Route::get('payments', [CommercialBillingController::class, 'payments']);
                Route::post('payments', [CommercialBillingController::class, 'submitPayment']);
                Route::get('payments/{payment}', [CommercialBillingController::class, 'payment'])->whereUuid('payment');
                Route::post('payments/{payment}/proof', [CommercialBillingController::class, 'uploadPaymentProof'])->whereUuid('payment');
                Route::get('payments/{payment}/proof', [CommercialBillingController::class, 'paymentProof'])->whereUuid('payment');

                // Monthly subscription payments (Phase 3, W3): the owner submits, owner and manager read.
                Route::prefix('subscription')->group(base_path('routes/subscription_payments_owner.php'));

                // Monthly billing Phase 3 (invoices): the restaurant's own subscription invoices and payment receipts (read only).
                Route::get('subscription/invoices', [\App\Http\Controllers\Api\V1\SubscriptionInvoiceController::class, 'index']);
                Route::get('subscription/invoices/{invoice}', [\App\Http\Controllers\Api\V1\SubscriptionInvoiceController::class, 'show'])->whereUuid('invoice');
                Route::get('subscription/invoices/{invoice}/pdf', [\App\Http\Controllers\Api\V1\SubscriptionInvoiceController::class, 'pdf'])->whereUuid('invoice');
                Route::get('subscription/payments/{payment}/receipt', [\App\Http\Controllers\Api\V1\SubscriptionInvoiceController::class, 'receipt'])->whereUuid('payment');
                // Owner request to leave the monthly plan for pay-as-you-go at the end of the paid period (same service and checks as the SuperAdmin path).
                Route::get('subscription/model-transition', [\App\Http\Controllers\Api\V1\OwnerBillingModelController::class, 'show']);
                Route::post('subscription/model-transition', [\App\Http\Controllers\Api\V1\OwnerBillingModelController::class, 'schedule'])->middleware(['business.role:owner', 'throttle:10,1,owner-model-transition']);
                Route::delete('subscription/model-transition/{transition}', [\App\Http\Controllers\Api\V1\OwnerBillingModelController::class, 'cancel'])->whereUuid('transition')->middleware(['business.role:owner', 'throttle:10,1,owner-model-transition-cancel']);

                // Prepaid wallet: owners and managers can look; only the owner can submit a manual top-up claim.
                // Wallet top-ups are a separate flow from the statement payments above.
                Route::prefix('wallet')->group(function () {
                    Route::get('/', [WalletController::class, 'overview']);
                    Route::get('transactions', [WalletController::class, 'transactions']);
                    Route::get('topups', [WalletController::class, 'topUps']);
                    Route::get('topups/{topUp}', [WalletController::class, 'topUp'])->whereUuid('topUp');
                    Route::get('topups/{topUp}/proof', [WalletController::class, 'topUpProof'])->whereUuid('topUp');
                    Route::post('topups', [WalletController::class, 'submitTopUp'])->middleware(['business.role:owner', 'throttle:20,1,post-topups']);
                });
            });

            // Owner and manager AI usage/billing reads; owner-only mutations.
            Route::prefix('ai')->group(function () {
                Route::middleware('business.role:owner,manager')->group(function () {
                    Route::get('usage', [AiBillingController::class, 'ownerOverview']);
                    Route::get('provider', [AiBillingController::class, 'ownerProvider']);
                    Route::get('models', [AiBillingController::class, 'ownerModels']);
                    Route::get('provider-calls', [AiBillingController::class, 'ownerCalls']);
                    Route::get('statements', [AiBillingController::class, 'ownerStatements']);
                    Route::get('statements/{statement}', [AiBillingController::class, 'ownerStatement']);
                });
                Route::middleware('business.role:owner')->group(function () {
                    Route::patch('provider', [AiBillingController::class, 'ownerUpdateProvider']);
                    Route::put('credential', [AiBillingController::class, 'ownerCredential']);
                    Route::delete('credential', [AiBillingController::class, 'ownerRemoveCredential']);
                });
            });

            // Subscription & Plans (Owner & Manager)
            Route::middleware('business.role:owner,manager')->group(function () {
                Route::get('subscription', [SubscriptionController::class, 'show']);
                Route::get('subscription/plans', [SubscriptionController::class, 'plans']);
            });

            // Workspace
            Route::get('workspace', [WorkspaceController::class, 'show']);
            Route::patch('workspace', [WorkspaceController::class, 'update'])->middleware('business.role:owner,manager');
            Route::post('workspace/logo', [WorkspaceController::class, 'uploadLogo'])->middleware('business.role:owner,manager');

            // Website tab: colour, fonts, slider banners and announcement bar of the public storefront.
            // Phase 7: reading stays open (saved settings are history); every change needs the website_customization module.
            Route::middleware('business.role:owner,manager')->prefix('website-settings')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\V1\WebsiteSettingsController::class, 'show']);
                Route::put('/', [\App\Http\Controllers\Api\V1\WebsiteSettingsController::class, 'update'])->middleware('premium:website_customization');
                Route::post('banners', [\App\Http\Controllers\Api\V1\WebsiteSettingsController::class, 'uploadBanner'])->middleware('premium:website_customization');
                Route::delete('banners/{id}', [\App\Http\Controllers\Api\V1\WebsiteSettingsController::class, 'deleteBanner'])->middleware('premium:website_customization');
            });

            Route::middleware('business.role:owner,manager')->prefix('kitchen-stations')->group(function () {
                Route::get('/', [KitchenStationController::class, 'index']);
                Route::post('/', [KitchenStationController::class, 'store']);
                Route::post('{station}/pairing-code', [KitchenStationController::class, 'generatePairingCode']);
                Route::post('{station}/revoke', [KitchenStationController::class, 'revoke']);
            });

            // Table Ordering Settings (Restaurant QR Menu)
            Route::get('table-ordering/settings', [StorefrontController::class, 'tableSettings']);
            Route::get('table-ordering/domain', [StorefrontController::class, 'storefrontDomain']);
            Route::put('table-ordering/domain', [StorefrontController::class, 'updateStorefrontDomain'])->middleware(['business.role:owner,manager', 'premium:public_storefront']);
            Route::post('table-ordering/domain/verify', [StorefrontController::class, 'verifyStorefrontDomain'])->middleware(['business.role:owner,manager', 'premium:public_storefront']);
            Route::put('table-ordering/settings', [StorefrontController::class, 'updateTableSettings'])->middleware('business.role:owner,manager');
            Route::post('table-ordering/tables/{tableNumber}/rotate-token', [StorefrontController::class, 'rotateTableToken'])->middleware('business.role:owner,manager');

            // WhatsApp Gateway Connection
            Route::prefix('whatsapp')->group(function () {
                Route::get('connection', [WhatsAppConnectionController::class, 'show']);
                Route::get('meta-config', [MetaConnectController::class, 'embeddedConfig']);

                // WhatsApp connection mutating actions (Owner only with rate limiting)
                Route::middleware(['business.role:owner', 'throttle:15,1'])->group(function () {
                    Route::post('connect', [WhatsAppConnectionController::class, 'connect']);
                    Route::get('connection/qr', [WhatsAppConnectionController::class, 'qr']);
                    Route::post('reconnect', [WhatsAppConnectionController::class, 'reconnect']);
                    Route::delete('connection', [WhatsAppConnectionController::class, 'disconnect']);
                    Route::post('meta-connect', [MetaConnectController::class, 'connect']);
                    Route::post('switch-baileys', [MetaConnectController::class, 'switchToBaileys']);
                });
            });

            // Live WhatsApp Conversations & Inbox (requires 'inbox' capability)
            Route::middleware('capability:inbox')->group(function () {
                Route::get('conversations', [ConversationController::class, 'index']);
                Route::post('conversations/test', [ConversationController::class, 'createTestConversation'])->middleware(['business.role:owner,manager', 'throttle:10,1', 'premium:whatsapp_gateway']);
                Route::get('conversations/{id}', [ConversationController::class, 'show']);
                Route::get('conversations/{id}/messages', [ConversationController::class, 'messages']);
                Route::get('conversations/{id}/messages/search', [ConversationController::class, 'searchMessages']);
                Route::get('conversations/{id}/search-messages', [ConversationController::class, 'searchMessages']);
                Route::get('conversations/{id}/messages/{messageId}/context', [ConversationController::class, 'messageContext']);
                Route::get('conversations/{id}/messages/{messageId}/media', [ConversationController::class, 'showMedia']);
                Route::post('conversations/{id}/messages', [ConversationController::class, 'sendMessage'])->middleware(['throttle:60,1', 'premium:whatsapp_gateway']);
                Route::post('conversations/{id}/takeover', [ConversationController::class, 'takeover'])->middleware(['throttle:30,1', 'premium:whatsapp_gateway']);
                Route::post('conversations/{id}/return-to-ai', [ConversationController::class, 'returnToAi'])->middleware(['throttle:30,1', 'premium:whatsapp_gateway']);
                Route::post('conversations/{id}/pause-ai', [ConversationController::class, 'pauseAi'])->middleware(['throttle:30,1', 'premium:whatsapp_gateway']);
                Route::post('conversations/{id}/resume-ai', [ConversationController::class, 'resumeAi'])->middleware(['throttle:30,1', 'premium:whatsapp_gateway']);
                Route::post('conversations/{id}/read', [ConversationController::class, 'markAsRead']);
                Route::post('conversations/{id}/unread', [ConversationController::class, 'markAsUnread']);
                Route::post('conversations/{id}/pin', [ConversationController::class, 'pin']);
                Route::post('conversations/{id}/unpin', [ConversationController::class, 'unpin']);
                Route::post('conversations/{id}/archive', [ConversationController::class, 'archive']);
                Route::post('conversations/{id}/unarchive', [ConversationController::class, 'unarchive']);
                Route::get('conversations/{id}/active-order', [ConversationController::class, 'activeOrder']);
                Route::get('conversations/{id}/presence', [ConversationController::class, 'presence']);
                Route::get('conversations/{id}/profile-picture', [ConversationController::class, 'profilePicture']);

                // Destructive / High-Privilege Inbox Management (Owner & Manager only)
                Route::middleware('business.role:owner,manager')->group(function () {
                    Route::post('conversations/{id}/block', [ConversationController::class, 'block'])->middleware('throttle:20,1');
                    Route::post('conversations/{id}/unblock', [ConversationController::class, 'unblock'])->middleware('throttle:20,1');
                    Route::post('conversations/{id}/clear', [ConversationController::class, 'clearChat'])->middleware('throttle:10,1');
                    Route::post('conversations/{id}/messages/bulk-delete', [ConversationController::class, 'bulkDeleteMessages'])->middleware('throttle:20,1');
                });
            });

            // Customers (requires 'customers' capability)
            Route::middleware('capability:customers')->group(function () {
                Route::get('customers', [CustomerController::class, 'index']);
                Route::post('customers', [CustomerController::class, 'store']);
                Route::get('customers/{id}', [CustomerController::class, 'show']);
                Route::patch('customers/{id}', [CustomerController::class, 'update']);
                Route::patch('customers/{id}/notes', [CustomerController::class, 'updateNotes']);
            });

            // Restaurant Menu (requires 'menu' capability)
            Route::middleware('capability:menu')->prefix('restaurant')->group(function () {
                Route::get('menu', [RestaurantMenuController::class, 'index']);
                Route::get('menu/items', [RestaurantMenuController::class, 'items']);
                Route::get('menu/categories', [RestaurantMenuController::class, 'categories']);

                // Deals & Combos Management (Must precede wildcard menu/{id} routes)
                Route::get('menu/deals', [RestaurantDealController::class, 'index']);
                Route::get('menu/deals/groups', [RestaurantDealController::class, 'indexGroups']);
                Route::get('menu/{id}', [RestaurantMenuController::class, 'show']);

                // Menu Flyers / Documents Upload
                Route::get('menu-flyers', [MenuFlyerController::class, 'index']);

                // Catalog Mutations (Owner & Manager only)
                Route::middleware('business.role:owner,manager')->group(function () {
                    Route::post('menu/deals', [RestaurantDealController::class, 'store']);
                    Route::post('menu/deals/groups', [RestaurantDealController::class, 'storeGroup']);
                    Route::post('menu/deals/bulk-delete', [RestaurantDealController::class, 'bulkDestroy']);
                    Route::post('menu/deals/groups/rename', [RestaurantDealController::class, 'renameGroup']);
                    Route::post('menu/deals/groups/delete', [RestaurantDealController::class, 'deleteGroup']);
                    Route::post('menu/deals/{id}/image', [MenuDealImageController::class, 'store']);
                    Route::delete('menu/deals/{id}/image', [MenuDealImageController::class, 'destroy']);
                    Route::patch('menu/deals/{id}', [RestaurantDealController::class, 'update']);
                    Route::delete('menu/deals/{id}', [RestaurantDealController::class, 'destroy']);
                    Route::patch('menu/deals/{id}/availability', [RestaurantDealController::class, 'toggleAvailability']);

                    Route::post('menu/categories/bulk-delete', [RestaurantMenuController::class, 'bulkDestroyCategories']);
                    Route::post('menu/items/bulk-delete', [RestaurantMenuController::class, 'bulkDestroy']);
                    Route::post('menu/bulk-import', [RestaurantMenuController::class, 'bulkImport']);
                    Route::post('menu/add-ons/detach', [RestaurantMenuController::class, 'detachAddOn']);
                    Route::post('menu/add-ons/attach', [RestaurantMenuController::class, 'attachAddOn']);
                    Route::post('menu/add-ons/delete-by-name', [RestaurantMenuController::class, 'deleteAddOnByName']);
                    Route::post('menu/categories', [RestaurantMenuController::class, 'storeCategory']);
                    Route::patch('menu/categories/{id}', [RestaurantMenuController::class, 'updateCategory']);
                    Route::delete('menu/categories/{id}', [RestaurantMenuController::class, 'destroyCategory']);
                    Route::post('menu', [RestaurantMenuController::class, 'store']);
                    Route::post('menu/{id}/image', [MenuItemImageController::class, 'store']);
                    Route::delete('menu/{id}/image', [MenuItemImageController::class, 'destroy']);
                    Route::patch('menu/{id}', [RestaurantMenuController::class, 'update']);
                    Route::delete('menu/{id}', [RestaurantMenuController::class, 'destroy']);

                    Route::post('menu-flyers', [MenuFlyerController::class, 'store']);
                    Route::delete('menu-flyers/{id}', [MenuFlyerController::class, 'destroy']);

                    // Menu import from image (plan feature menu_image_import): reads pictures with AI; nothing is saved until reviewed.
                    Route::middleware('premium:menu_image_import')->group(function () {
                        Route::post('menu-image-imports', [MenuImageImportController::class, 'store'])->middleware('throttle:10,1,menu-image-import-start');
                        Route::get('menu-image-imports/{id}', [MenuImageImportController::class, 'show'])->middleware('throttle:180,1,menu-image-import-read');
                    });
                });
            });

            // Restaurant Orders (requires 'orders' capability)
            Route::middleware('capability:orders')->group(function () {
                Route::prefix('restaurant')->group(function () {
                    Route::get('table-requests', [RestaurantTableServiceRequestController::class, 'index'])->middleware('business.role:owner,manager,operator');
                    Route::get('table-sessions', [RestaurantTableSettlementController::class, 'index'])->middleware('business.role:owner,manager,operator');
                    Route::get('table-sessions/{session}/bill', [RestaurantTableSettlementController::class, 'bill'])->middleware('business.role:owner,manager,operator');
                    Route::post('table-sessions/{session}/settle-and-close', [RestaurantTableSettlementController::class, 'settleAndClose'])->middleware('business.role:owner,manager,operator');
                    Route::get('order-change-requests', [RestaurantOrderChangeRequestController::class, 'index'])->middleware('business.role:owner,manager,operator');
                    Route::post('order-change-requests/{id}/acknowledge', [RestaurantOrderChangeRequestController::class, 'acknowledge'])->middleware('business.role:owner,manager,operator');
                    Route::post('order-change-requests/{id}/reject', [RestaurantOrderChangeRequestController::class, 'reject'])->middleware('business.role:owner,manager,operator');
                    Route::post('order-change-requests/{id}/resolve', [RestaurantOrderChangeRequestController::class, 'resolve'])->middleware('business.role:owner,manager,operator');
                    Route::post('table-requests/{id}/acknowledge', [RestaurantTableServiceRequestController::class, 'acknowledge'])->middleware('business.role:owner,manager,operator');
                    Route::post('table-requests/{id}/resolve', [RestaurantTableServiceRequestController::class, 'resolve'])->middleware('business.role:owner,manager,operator');
                    Route::get('kitchen/orders', [RestaurantKitchenController::class, 'index'])->middleware('business.role:owner,manager,operator');
                    Route::get('orders', [RestaurantOrderController::class, 'index']);
                    Route::post('orders', [RestaurantOrderController::class, 'store']);
                    Route::post('delivery-quote', [RestaurantOrderController::class, 'deliveryQuote']);
                    Route::get('orders/{id}', [RestaurantOrderController::class, 'show']);
                    Route::get('orders/{id}/receipt', [RestaurantOrderController::class, 'showReceipt'])->middleware('business.role:owner,manager');
                    Route::patch('orders/{id}/status', [RestaurantOrderController::class, 'updateStatus']);
                    Route::post('orders/{id}/confirm', [RestaurantOrderController::class, 'confirm']);
                    Route::post('orders/{id}/unconfirm', [RestaurantOrderController::class, 'unconfirm']);
                    Route::post('orders/{id}/start-preparing', [RestaurantOrderController::class, 'startPreparing']);
                    Route::post('orders/{id}/mark-ready', [RestaurantOrderController::class, 'markReady']);
                    Route::post('orders/{id}/complete', [RestaurantOrderController::class, 'complete']);
                    Route::post('orders/{id}/cancel', [RestaurantOrderController::class, 'cancel']);
                    Route::post('orders/{id}/verify-payment', [RestaurantOrderController::class, 'verifyPayment']);
                    Route::post('orders/{id}/settle-cash', [RestaurantOrderController::class, 'settleCash']);
                    Route::post('orders/{id}/reject-payment', [RestaurantOrderController::class, 'rejectPayment']);
                });

                // Top-level aliases
                Route::get('kitchen/orders', [RestaurantKitchenController::class, 'index'])->middleware('business.role:owner,manager,operator');
                Route::get('table-sessions', [RestaurantTableSettlementController::class, 'index'])->middleware('business.role:owner,manager,operator');
                Route::get('table-sessions/{session}/bill', [RestaurantTableSettlementController::class, 'bill'])->middleware('business.role:owner,manager,operator');
                Route::post('table-sessions/{session}/settle-and-close', [RestaurantTableSettlementController::class, 'settleAndClose'])->middleware('business.role:owner,manager,operator');
                Route::get('orders', [RestaurantOrderController::class, 'index']);
                Route::post('orders', [RestaurantOrderController::class, 'store']);
                Route::post('delivery-quote', [RestaurantOrderController::class, 'deliveryQuote']);
                Route::get('orders/{id}', [RestaurantOrderController::class, 'show']);
                Route::get('orders/{id}/receipt', [RestaurantOrderController::class, 'showReceipt'])->middleware('business.role:owner,manager');
                Route::patch('orders/{id}/status', [RestaurantOrderController::class, 'updateStatus']);
                Route::post('orders/{id}/confirm', [RestaurantOrderController::class, 'confirm']);
                Route::post('orders/{id}/unconfirm', [RestaurantOrderController::class, 'unconfirm']);
                Route::post('orders/{id}/start-preparing', [RestaurantOrderController::class, 'startPreparing']);
                Route::post('orders/{id}/mark-ready', [RestaurantOrderController::class, 'markReady']);
                Route::post('orders/{id}/complete', [RestaurantOrderController::class, 'complete']);
                Route::post('orders/{id}/cancel', [RestaurantOrderController::class, 'cancel']);
                Route::post('orders/{id}/verify-payment', [RestaurantOrderController::class, 'verifyPayment']);
                Route::post('orders/{id}/settle-cash', [RestaurantOrderController::class, 'settleCash']);
                Route::post('orders/{id}/reject-payment', [RestaurantOrderController::class, 'rejectPayment']);
            });

            // Knowledge Foundation (requires 'knowledge' capability)
            Route::middleware(['capability:knowledge', 'premium:knowledge_faqs'])->prefix('knowledge')->group(function () {
                Route::get('faqs', [KnowledgeController::class, 'faqs']);
                Route::get('sources', [KnowledgeController::class, 'sources']);

                // Knowledge Mutations (Owner & Manager only)
                Route::middleware('business.role:owner,manager')->group(function () {
                    Route::post('faqs', [KnowledgeController::class, 'storeFaq']);
                    Route::match(['put', 'patch'], 'faqs/{id}', [KnowledgeController::class, 'updateFaq'])->whereUuid('id');
                    Route::delete('faqs/{id}', [KnowledgeController::class, 'destroyFaq'])->whereUuid('id');

                    // Knowledge Sources (Website & Manual)
                    Route::post('sources/website', [KnowledgeController::class, 'syncWebsite']);
                    Route::post('sources/{id}/resync', [KnowledgeController::class, 'resyncSource'])->whereUuid('id');
                    Route::delete('sources/{id}', [KnowledgeController::class, 'destroySource'])->whereUuid('id');
                });
            });

            // Operational Analytics (requires 'analytics' capability, Owner & Manager only)
            Route::middleware(['capability:analytics', 'premium:analytics', 'business.role:owner,manager'])->group(function () {
                Route::get('analytics/overview', [AnalyticsController::class, 'overview']);
                Route::get('restaurant/analytics', [AnalyticsController::class, 'overview']);
            });

        });
    });

    // Monthly billing Phase 3 (lifecycle and entitlements): owner subscription read and SuperAdmin feature grants.
    require __DIR__.'/subscription_lifecycle.php';
});

/*
|--------------------------------------------------------------------------
| Internal Routes - OrderPilot Internal V1
|--------------------------------------------------------------------------
*/
Route::prefix('internal/v1')->group(function () {
    Route::get('health', function () {
        return response()->json([
            'status' => 'healthy',
            'timestamp' => now()->toIso8601String(),
        ]);
    });

    // Baileys Gateway Webhooks
    Route::post('whatsapp/events', [WhatsAppEventWebhookController::class, 'handle'])->middleware('throttle:1200,1');
});
