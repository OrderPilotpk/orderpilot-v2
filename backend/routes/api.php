<?php

use App\Http\Controllers\Api\Internal\WhatsAppEventWebhookController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\KnowledgeController;
use App\Http\Controllers\Api\V1\RestaurantMenuController;
use App\Http\Controllers\Api\V1\WhatsAppConnectionController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - OrderPilot V1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // Public Authentication
    Route::prefix('auth')->group(function () {
        Route::post('signup', [AuthController::class, 'signup']);
        Route::post('login', [AuthController::class, 'login']);
    });

    // Authenticated Routes
    Route::middleware('auth:sanctum')->group(function () {

        // User profile & logout
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        // Tenant-Scoped Workspace Routes
        Route::middleware(['tenant', 'business.member'])->group(function () {

            // Workspace
            Route::get('workspace', [WorkspaceController::class, 'show']);
            Route::patch('workspace', [WorkspaceController::class, 'update']);

            // WhatsApp Gateway Connection
            Route::prefix('whatsapp')->group(function () {
                Route::get('connection', [WhatsAppConnectionController::class, 'show']);
                Route::post('connect', [WhatsAppConnectionController::class, 'connect']);
                Route::get('connection/qr', [WhatsAppConnectionController::class, 'qr']);
                Route::post('reconnect', [WhatsAppConnectionController::class, 'reconnect']);
                Route::delete('connection', [WhatsAppConnectionController::class, 'disconnect']);
            });

            // Live WhatsApp Conversations & Inbox (requires 'inbox' capability)
            Route::middleware('capability:inbox')->group(function () {
                Route::get('conversations', [ConversationController::class, 'index']);
                Route::get('conversations/{id}', [ConversationController::class, 'show']);
                Route::get('conversations/{id}/messages', [ConversationController::class, 'messages']);
                Route::post('conversations/{id}/messages', [ConversationController::class, 'sendMessage']);
                Route::post('conversations/{id}/takeover', [ConversationController::class, 'takeover']);
                Route::post('conversations/{id}/return-to-ai', [ConversationController::class, 'returnToAi']);
                Route::post('conversations/{id}/read', [ConversationController::class, 'markAsRead']);
            });

            // Customers (requires 'customers' capability)
            Route::middleware('capability:customers')->group(function () {
                Route::get('customers', [CustomerController::class, 'index']);
                Route::post('customers', [CustomerController::class, 'store']);
                Route::get('customers/{id}', [CustomerController::class, 'show']);
                Route::patch('customers/{id}', [CustomerController::class, 'update']);
            });

            // Restaurant Menu (requires 'menu' capability)
            Route::middleware('capability:menu')->prefix('restaurant')->group(function () {
                Route::get('menu', [RestaurantMenuController::class, 'index']);
                Route::get('menu/categories', [RestaurantMenuController::class, 'categories']);
                Route::post('menu', [RestaurantMenuController::class, 'store']);
                Route::get('menu/{id}', [RestaurantMenuController::class, 'show']);
                Route::patch('menu/{id}', [RestaurantMenuController::class, 'update']);
                Route::delete('menu/{id}', [RestaurantMenuController::class, 'destroy']);
            });

            // Knowledge Foundation (requires 'knowledge' capability)
            Route::middleware('capability:knowledge')->prefix('knowledge')->group(function () {
                Route::get('sources', [KnowledgeController::class, 'sources']);
                Route::post('sources', [KnowledgeController::class, 'storeSource']);
                Route::get('faqs', [KnowledgeController::class, 'faqs']);
                Route::post('faqs', [KnowledgeController::class, 'storeFaq']);
                Route::delete('faqs/{id}', [KnowledgeController::class, 'destroyFaq']);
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
    Route::post('whatsapp/events', [WhatsAppEventWebhookController::class, 'handle']);

        Route::prefix('ai/tools')->group(function () {
            Route::post('catalog/search', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'searchCatalog']);
            Route::get('catalog/items/{id}', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'getCatalogItem']);
            Route::get('business/info', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'getBusinessInfo']);
            Route::post('knowledge/search', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'searchKnowledge']);

            // Phase 4: Transactional Restaurant Tools
            Route::get('cart', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'getCart']);
            Route::post('cart/items', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'addToCart']);
            Route::patch('cart/items/{id}', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'updateQuantity']);
            Route::post('cart/items/update', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'updateQuantity']);
            Route::delete('cart/items/{id}', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'removeFromCart']);
            Route::post('cart/items/remove', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'removeFromCart']);
            Route::post('orders', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'createOrder']);
        });

    // Knowledge Ingestion Result (n8n RAG workflow callback)
    Route::post('knowledge/index-result', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'indexResult']);
});
