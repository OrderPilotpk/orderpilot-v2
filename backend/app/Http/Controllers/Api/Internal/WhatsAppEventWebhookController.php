<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Services\GatewayEventProcessor;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WhatsAppEventWebhookController extends Controller
{
    public function __construct(
        private readonly GatewayEventProcessor $processor
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $secret = $request->header('X-Gateway-Secret');
        $expectedSecret = config('services.whatsapp_gateway.secret') ?: env('GATEWAY_SECRET');

        if (empty($expectedSecret) || empty($secret) || !hash_equals((string) $expectedSecret, (string) $secret)) {
            Log::warning('Unauthorized gateway webhook attempt', ['ip' => $request->ip()]);
            return ApiResponse::error('UNAUTHORIZED', 'Invalid gateway secret', 401);
        }

        $validated = $request->validate([
            'event_id' => 'required|string',
            'event_type' => 'required|string',
            'session_id' => 'required|string',
            'connection_id' => 'nullable|string',
            'occurred_at' => 'nullable|string',
            'payload' => 'present|array',
        ]);

        $result = $this->processor->process($validated);

        return response()->json($result);
    }
}
