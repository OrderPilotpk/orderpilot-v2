<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Alias for internal routes without /api prefix
Route::prefix('internal/v1')->group(function () {
    Route::post('whatsapp/events', [\App\Http\Controllers\Api\Internal\WhatsAppEventWebhookController::class, 'handle']);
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
    Route::post('knowledge/index-result', [\App\Http\Controllers\Api\Internal\AiToolController::class, 'indexResult']);
});
