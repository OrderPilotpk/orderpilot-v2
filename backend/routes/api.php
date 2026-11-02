<?php

use App\Http\Controllers\Api\Internal\WhatsAppEventWebhookController;
use App\Http\Controllers\Api\V1\AiBillingController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CommercialBillingAdminController;
use App\Http\Controllers\Api\V1\CommercialBillingController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\FinanceAdminController;
use App\Http\Controllers\Api\V1\KnowledgeController;
use App\Http\Controllers\Api\V1\KdsController;
use App\Http\Controllers\Api\V1\KitchenStationController;
use App\Http\Controllers\Api\V1\MenuFlyerController;
use App\Http\Controllers\Api\V1\MetaConnectController;
use App\Http\Controllers\Api\V1\MetaWebhookController;
use App\Http\Controllers\Api\V1\RestaurantDealController;
use App\Http\Controllers\Api\V1\RestaurantKitchenController;
use App\Http\Controllers\Api\V1\RestaurantMenuController;
use App\Http\Controllers\Api\V1\RestaurantOrderController;
use App\Http\Controllers\Api\V1\RestaurantOrderChangeRequestController;
use App\Http\Controllers\Api\V1\RestaurantTableServiceRequestController;
use App\Http\Controllers\Api\V1\RestaurantTableSettlementController;
use App\Http\Controllers\Api\V1\StorefrontController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\SubscriptionBillingAdminController;
use App\Http\Controllers\Api\V1\SubscriptionBillingController;
use App\Http\Controllers\Api\V1\SuperAdminController;
use App\Http\Controllers\Api\V1\WhatsAppConnectionController;
use App\Http\Controllers\Api\V1\WorkspaceController;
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

    // Public, server-authoritative Monthly subscription catalog.
    Route::get('subscription-billing/plans', [SubscriptionBillingController::class, 'plans'])->middleware('throttle:60,1');

    // Public Meta WhatsApp Cloud API Webhooks
    // Meta sends from a small pool of addresses and in bursts: the limits are high, but not unlimited.
    Route::get('whatsapp/meta-webhook', [MetaWebhookController::class, 'verify'])->middleware('throttle:60,1');
    Route::post('whatsapp/meta-webhook', [MetaWebhookController::class, 'handle'])->middleware('throttle:1200,1');

    // Public Authentication
    Route::prefix('auth')->middleware('throttle:10,1')->group(function () {
        Route::post('signup', [AuthController::class, 'signup']);
        Route::post('login', [AuthController::class, 'login']);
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

    // Public Customer Storefront
    Route::prefix('storefront')->group(function () {
        // Public pages: generous (phones on one mobile network share an address), but a flood is stopped.
        Route::get('resolve', [StorefrontController::class, 'resolveHost'])->middleware('throttle:120,1');
        Route::get('{slug}/menu', [StorefrontController::class, 'menu'])->middleware('throttle:240,1');
        Route::get('{slug}/table/validate', [StorefrontController::class, 'validateTableToken'])->middleware('throttle:60,1');
        Route::post('{slug}/table/session/resolve', [StorefrontController::class, 'resolveTableSession'])->middleware('throttle:30,1');
        Route::get('{slug}/table/session', [StorefrontController::class, 'tableSessionHub'])->middleware('throttle:60,1');
        Route::post('{slug}/table/session/requests', [StorefrontController::class, 'createTableServiceRequest'])->middleware('throttle:20,1');
        Route::post('{slug}/table/session/order-requests', [StorefrontController::class, 'createOrderChangeRequest'])->middleware('throttle:20,1');
        Route::post('{slug}/orders', [StorefrontController::class, 'placeOrder'])
            ->middleware([RejectOversizedPublicOrderRequest::class, 'throttle:30,1']);
        Route::post('{slug}/web-orders', [StorefrontController::class, 'placeWebOrder'])
            ->middleware([RejectOversizedPublicOrderRequest::class, 'throttle:30,1']);
        Route::post('{slug}/delivery-quote', [StorefrontController::class, 'deliveryQuote'])
            ->middleware('throttle:30,1');
        Route::get('orders/{orderId}/status', [StorefrontController::class, 'orderStatus'])
            ->middleware(ThrottlePublicOrderTracking::class);
    });

    // Authenticated Routes
    Route::middleware('auth:sanctum')->group(function () {

        // User profile & logout
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::patch('auth/me', [AuthController::class, 'updateProfile']);

        // Super Admin Platform Routes (requires superadmin flag)
        Route::middleware(EnsureSuperAdmin::class)->prefix('superadmin')->group(function () {
            Route::get('overview', [SuperAdminController::class, 'overview']);
            Route::get('businesses', [SuperAdminController::class, 'businesses']);
            Route::post('businesses', [SuperAdminController::class, 'storeBusiness']);
            Route::get('businesses/{id}', [SuperAdminController::class, 'showBusiness']);
            Route::post('businesses/{id}/approve', [SuperAdminController::class, 'approveBusiness']);
            Route::post('businesses/{id}/reject', [SuperAdminController::class, 'rejectBusiness']);
            Route::post('businesses/{id}/toggle-status', [SuperAdminController::class, 'toggleBusinessStatus']);
            Route::post('businesses/{id}/toggle-ai', [SuperAdminController::class, 'toggleBusinessAi']);
            Route::delete('businesses/{id}', [SuperAdminController::class, 'destroyBusiness']);
            Route::post('businesses/{id}/restore', [SuperAdminController::class, 'restoreBusiness']);
            Route::delete('businesses/{id}/purge', [SuperAdminController::class, 'purgeBusiness']);
            Route::post('businesses/{id}/impersonate', [SuperAdminController::class, 'impersonateToken']);
            Route::post('businesses/{id}/whatsapp/disconnect', [SuperAdminController::class, 'disconnectWhatsApp']);
            Route::post('businesses/{id}/whatsapp/reconnect', [SuperAdminController::class, 'reconnectWhatsApp']);
            Route::post('businesses/{id}/whatsapp/generate-qr', [SuperAdminController::class, 'generateQrWhatsApp']);
            Route::get('system-health', [SuperAdminController::class, 'systemHealth']);
            Route::get('bot-health', [SuperAdminController::class, 'botHealth']);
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

            // Unified SuperAdmin Finance routes (D2.07: V3 Section 08)
            Route::prefix('finance')->group(function () {
                Route::get('overview', [FinanceAdminController::class, 'overview']);
                Route::get('payments', [FinanceAdminController::class, 'payments']);
            });

            // Commercial Billing is separate from internal AI & Platform Costs.
            Route::prefix('commercial-billing')->group(function () {
                Route::get('setup/policy', [CommercialBillingAdminController::class, 'getPlatformPolicy']);
                Route::patch('setup/policy', [CommercialBillingAdminController::class, 'updatePlatformPolicy']);
                Route::get('setup/receiving-accounts', [CommercialBillingAdminController::class, 'receivingAccounts']);
                Route::post('setup/receiving-accounts', [CommercialBillingAdminController::class, 'createReceivingAccount']);
                Route::patch('setup/receiving-accounts/{account}', [CommercialBillingAdminController::class, 'updateReceivingAccount'])->whereUuid('account');
                Route::get('setup/audit', [CommercialBillingAdminController::class, 'setupAudit']);
                Route::get('overview', [CommercialBillingAdminController::class, 'overview']);
                Route::get('businesses', [CommercialBillingAdminController::class, 'businesses']);
                Route::get('statements', [CommercialBillingAdminController::class, 'allStatements']);
                Route::get('payments', [CommercialBillingAdminController::class, 'payments']);
                Route::get('payments/{payment}', [CommercialBillingAdminController::class, 'payment'])->whereUuid('payment');
                Route::get('payments/{payment}/proof', [CommercialBillingAdminController::class, 'paymentProof'])->whereUuid('payment');
                Route::post('payments/{payment}/verify', [CommercialBillingAdminController::class, 'verifyPayment'])->whereUuid('payment');
                Route::post('payments/{payment}/reject', [CommercialBillingAdminController::class, 'rejectPayment'])->whereUuid('payment');
                Route::post('payments/{payment}/reverse', [CommercialBillingAdminController::class, 'reversePayment'])->whereUuid('payment');
                Route::get('businesses/{business}', [CommercialBillingAdminController::class, 'business']);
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
                Route::post('businesses/{business}/ppo-cutoff/preview', [CommercialBillingAdminController::class, 'previewPpoCutoff']);
                Route::post('businesses/{business}/ppo-cutoff/reconcile', [CommercialBillingAdminController::class, 'reconcilePpoCutoff']);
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

            Route::prefix('subscription-billing')->group(function () {
                Route::get('overview', [SubscriptionBillingAdminController::class, 'overview']);
                Route::get('businesses', [SubscriptionBillingAdminController::class, 'businesses']);
                Route::get('businesses/{business}/invoices', [SubscriptionBillingAdminController::class, 'invoices']);
                Route::get('businesses/{business}/audit', [SubscriptionBillingAdminController::class, 'billingAudit']);
                Route::post('businesses/{business}/operational-hold/preview', [SubscriptionBillingAdminController::class, 'previewOperationalHold']);
                Route::post('businesses/{business}/operational-hold/confirm', [SubscriptionBillingAdminController::class, 'confirmOperationalHold']);
                Route::post('businesses/{business}/trial-extension/preview', [SubscriptionBillingAdminController::class, 'previewTrialExtension']);
                Route::post('businesses/{business}/trial-extension/confirm', [SubscriptionBillingAdminController::class, 'confirmTrialExtension']);
                Route::get('businesses/{business}/plan-change', [SubscriptionBillingAdminController::class, 'planChange']);
                Route::post('businesses/{business}/plan-change/preview', [SubscriptionBillingAdminController::class, 'previewPlanChange']);
                Route::post('businesses/{business}/plan-change/confirm', [SubscriptionBillingAdminController::class, 'confirmPlanChange']);
                Route::post('businesses/{business}/plan-change/{change}/cancel', [SubscriptionBillingAdminController::class, 'cancelPlanChange'])->whereUuid('change');
                Route::post('businesses/{business}/model-switch/preview', [SubscriptionBillingAdminController::class, 'previewModelSwitch']);
                Route::post('businesses/{business}/model-switch/confirm', [SubscriptionBillingAdminController::class, 'confirmModelSwitch']);
                Route::get('businesses/{business}/invoices/{invoice}', [SubscriptionBillingAdminController::class, 'invoice'])->whereUuid('invoice');
                Route::get('businesses/{business}', [SubscriptionBillingAdminController::class, 'business']);
                Route::get('payments', [SubscriptionBillingAdminController::class, 'payments']);
                Route::get('plans', [SubscriptionBillingAdminController::class, 'plans']);
                Route::post('plans', [SubscriptionBillingAdminController::class, 'storePlan']);
                Route::get('plans/{plan}', [SubscriptionBillingAdminController::class, 'plan']);
                Route::get('plans/{plan}/subscribers', [SubscriptionBillingAdminController::class, 'planSubscribers']);
                Route::patch('plans/{plan}', [SubscriptionBillingAdminController::class, 'updatePlan']);
                Route::post('plans/{plan}/versions', [SubscriptionBillingAdminController::class, 'createPlanVersion']);
                Route::post('plans/{plan}/publish', [SubscriptionBillingAdminController::class, 'publishPlan']);
                Route::post('plans/{plan}/unpublish', [SubscriptionBillingAdminController::class, 'unpublishPlan']);
                Route::post('plans/{plan}/archive', [SubscriptionBillingAdminController::class, 'archivePlan']);
                Route::get('payments/{payment}', [SubscriptionBillingAdminController::class, 'payment'])->whereUuid('payment');
                Route::get('payments/{payment}/proof', [SubscriptionBillingAdminController::class, 'proof'])->whereUuid('payment');
                Route::post('payments/{payment}/verify', [SubscriptionBillingAdminController::class, 'verify'])->whereUuid('payment');
                Route::post('payments/{payment}/reject', [SubscriptionBillingAdminController::class, 'reject'])->whereUuid('payment');
                Route::post('payments/{payment}/reverse', [SubscriptionBillingAdminController::class, 'reverse'])->whereUuid('payment');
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
                Route::post('managed-credential/test', [AiBillingController::class, 'testManagedCredential'])->middleware('throttle:5,1');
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
            Route::post('businesses/{business}/ai/credential/test', [AiBillingController::class, 'adminVerifyCredential'])->middleware('throttle:5,1');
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
                Route::get('orders', [CommercialBillingController::class, 'orders']);
                Route::get('orders/{order}', [CommercialBillingController::class, 'order'])->whereUuid('order');
                Route::get('statements', [CommercialBillingController::class, 'statements']);
                Route::get('statements/{statement}', [CommercialBillingController::class, 'statement'])->whereUuid('statement');
                Route::get('statements/{statement}/pdf', [CommercialBillingController::class, 'statementPdf'])->whereUuid('statement');
                Route::get('payments', [CommercialBillingController::class, 'payments']);
                Route::post('payments', [CommercialBillingController::class, 'submitPayment']);
                Route::get('payments/{payment}', [CommercialBillingController::class, 'payment'])->whereUuid('payment');
                Route::post('payments/{payment}/proof', [CommercialBillingController::class, 'uploadPaymentProof'])->whereUuid('payment');
                Route::get('payments/{payment}/proof', [CommercialBillingController::class, 'paymentProof'])->whereUuid('payment');
            });

            Route::middleware('business.role:owner,manager')->prefix('subscription-billing')->group(function () {
                Route::get('overview', [SubscriptionBillingController::class, 'overview']);
                Route::get('invoices', [SubscriptionBillingController::class, 'invoices']);
                Route::get('invoices/{invoice}', [SubscriptionBillingController::class, 'invoice'])->whereUuid('invoice');
                Route::get('receiving-accounts', [SubscriptionBillingController::class, 'receivingAccounts']);
                Route::get('payments', [SubscriptionBillingController::class, 'payments']);
                Route::post('payments', [SubscriptionBillingController::class, 'submit']);
                Route::get('payments/{payment}', [SubscriptionBillingController::class, 'payment'])->whereUuid('payment');
                Route::post('payments/{payment}/proof', [SubscriptionBillingController::class, 'uploadProof'])->whereUuid('payment');
                Route::get('payments/{payment}/proof', [SubscriptionBillingController::class, 'proof'])->whereUuid('payment');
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

            Route::middleware('business.role:owner,manager')->prefix('kitchen-stations')->group(function () {
                Route::get('/', [KitchenStationController::class, 'index']);
                Route::post('/', [KitchenStationController::class, 'store']);
                Route::post('{station}/pairing-code', [KitchenStationController::class, 'generatePairingCode']);
                Route::post('{station}/revoke', [KitchenStationController::class, 'revoke']);
            });

            // Table Ordering Settings (Restaurant QR Menu)
            Route::get('table-ordering/settings', [StorefrontController::class, 'tableSettings']);
            Route::get('table-ordering/domain', [StorefrontController::class, 'storefrontDomain']);
            Route::put('table-ordering/domain', [StorefrontController::class, 'updateStorefrontDomain'])->middleware('business.role:owner,manager');
            Route::post('table-ordering/domain/verify', [StorefrontController::class, 'verifyStorefrontDomain'])->middleware('business.role:owner,manager');
            Route::put('table-ordering/settings', [StorefrontController::class, 'updateTableSettings'])->middleware('business.role:owner,manager');
            Route::post('table-ordering/tables/{tableNumber}/rotate-token', [StorefrontController::class, 'rotateTableToken'])->middleware('business.role:owner,manager');

            // WhatsApp Gateway Connection
            Route::prefix('whatsapp')->group(function () {
                Route::get('connection', [WhatsAppConnectionController::class, 'show']);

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
                Route::post('conversations/test', [ConversationController::class, 'createTestConversation'])->middleware(['business.role:owner,manager', 'throttle:10,1']);
                Route::get('conversations/{id}', [ConversationController::class, 'show']);
                Route::get('conversations/{id}/messages', [ConversationController::class, 'messages']);
                Route::get('conversations/{id}/messages/search', [ConversationController::class, 'searchMessages']);
                Route::get('conversations/{id}/search-messages', [ConversationController::class, 'searchMessages']);
                Route::get('conversations/{id}/messages/{messageId}/context', [ConversationController::class, 'messageContext']);
                Route::get('conversations/{id}/messages/{messageId}/media', [ConversationController::class, 'showMedia']);
                Route::post('conversations/{id}/messages', [ConversationController::class, 'sendMessage'])->middleware('throttle:60,1');
                Route::post('conversations/{id}/takeover', [ConversationController::class, 'takeover'])->middleware('throttle:30,1');
                Route::post('conversations/{id}/return-to-ai', [ConversationController::class, 'returnToAi'])->middleware('throttle:30,1');
                Route::post('conversations/{id}/pause-ai', [ConversationController::class, 'pauseAi'])->middleware('throttle:30,1');
                Route::post('conversations/{id}/resume-ai', [ConversationController::class, 'resumeAi'])->middleware('throttle:30,1');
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
                    Route::patch('menu/{id}', [RestaurantMenuController::class, 'update']);
                    Route::delete('menu/{id}', [RestaurantMenuController::class, 'destroy']);

                    Route::post('menu-flyers', [MenuFlyerController::class, 'store']);
                    Route::delete('menu-flyers/{id}', [MenuFlyerController::class, 'destroy']);
                });
            });

            // Restaurant Orders (requires 'orders' capability)
            Route::middleware('capability:orders')->group(function () {
                Route::prefix('restaurant')->group(function () {
                    Route::get('table-requests', [RestaurantTableServiceRequestController::class, 'index'])->middleware('business.role:owner,manager,operator');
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
            Route::middleware('capability:knowledge')->prefix('knowledge')->group(function () {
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
            Route::middleware(['capability:analytics', 'business.role:owner,manager'])->group(function () {
                Route::get('analytics/overview', [AnalyticsController::class, 'overview']);
                Route::get('restaurant/analytics', [AnalyticsController::class, 'overview']);
            });

        });
    });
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
