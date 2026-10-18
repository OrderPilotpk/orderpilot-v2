<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Services\WhatsAppService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsAppConnectionController extends Controller
{
    public function __construct(
        private readonly WhatsAppService $whatsAppService
    ) {}

    public function show(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $conn = $this->whatsAppService->getConnection($business);

        $baileysEnabled = $business->hasFeature('baileys_gateway');
        $metaEnabled = $business->hasFeature('meta_cloud_api');

        $status = $conn->status;
        $qrCode = $conn->qr_code;

        // If Baileys is disabled, suppress Baileys QR code and pending statuses
        if (! $baileysEnabled) {
            $qrCode = null;
            if ($conn->transport === 'baileys' && ! in_array($status, ['connected', 'paused'])) {
                $status = 'disconnected';
            }
        }

        if (! $metaEnabled && $conn->transport === 'meta_cloud' && ! in_array($status, ['connected', 'paused'])) {
            $status = 'disconnected';
        }

        if (! $baileysEnabled && ! $metaEnabled && ! in_array($status, ['connected', 'paused'])) {
            $status = 'disconnected';
            $qrCode = null;
        }

        $isActive = in_array($status, ['connected', 'paused']);

        return ApiResponse::success([
            'status' => $status,
            'transport' => $conn->transport ?? 'baileys',
            'coex_enabled' => $isActive ? (bool) $conn->coex_enabled : false,
            'coex_status' => $isActive ? $conn->coex_status : null,
            'meta_waba_id' => $isActive ? $conn->meta_waba_id : null,
            'meta_phone_number_id' => $isActive ? $conn->meta_phone_number_id : null,
            'phone' => $isActive ? ($conn->display_phone_number ?? ($conn->transport === 'baileys' ? $conn->phone_number_id : null)) : null,
            'display_phone_number' => $isActive ? $conn->display_phone_number : null,
            'phone_number_id' => $isActive ? ($conn->phone_number_id ?? $conn->meta_phone_number_id) : null,
            'connected_at' => $conn->connected_at?->toISOString() ?? $conn->last_connected_at?->toISOString(),
            'last_seen_at' => $conn->last_seen_at?->toISOString(),
            'last_error' => $conn->last_error,
            'features' => [
                'baileys_gateway' => $baileysEnabled,
                'meta_cloud_api' => $metaEnabled,
            ],
        ]);
    }

    public function connect(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (! $business->hasFeature('baileys_gateway')) {
            return ApiResponse::error('FEATURE_DISABLED', 'Baileys Web Gateway is not enabled for this workspace. Please contact administrator.', 403);
        }
        $result = $this->whatsAppService->connect($business);

        return ApiResponse::success($result);
    }

    public function qr(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (! $business->hasFeature('baileys_gateway')) {
            return ApiResponse::error('FEATURE_DISABLED', 'Baileys Web Gateway is not enabled for this workspace.', 403);
        }
        $conn = $this->whatsAppService->getConnection($business);
        $qr = $this->whatsAppService->getQr($business);

        return ApiResponse::success([
            'qr_code' => $qr,
            'status' => $conn->fresh()?->status ?? $conn->status,
        ]);
    }

    public function reconnect(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (! $business->hasFeature('baileys_gateway')) {
            return ApiResponse::error('FEATURE_DISABLED', 'Baileys Web Gateway is not enabled for this workspace.', 403);
        }
        $result = $this->whatsAppService->reconnect($business);

        if (isset($result['status']) && $result['status'] === 'failed') {
            return ApiResponse::error('RECONNECT_FAILED', $result['error'] ?? 'Failed to reconnect to WhatsApp gateway.', 500);
        }

        return ApiResponse::success($result);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $connectionId = $request->input('connection_id');
        $success = $this->whatsAppService->disconnect($business, $connectionId);

        if (! $success) {
            return ApiResponse::error('DISCONNECT_FAILED', 'Failed to disconnect WhatsApp gateway session or ambiguous connection.', 400);
        }

        return ApiResponse::success(['message' => 'WhatsApp disconnected successfully.']);
    }

    public function pause(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $connectionId = $request->input('connection_id');
        $success = $this->whatsAppService->pause($business, $connectionId);

        if (! $success) {
            return ApiResponse::error('PAUSE_FAILED', 'Cannot pause WhatsApp connection that is not connected or ambiguous connection.', 400);
        }

        return ApiResponse::success(['message' => 'WhatsApp connection paused successfully.']);
    }

    public function resume(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $connectionId = $request->input('connection_id');
        $success = $this->whatsAppService->resume($business, $connectionId);

        if (! $success) {
            return ApiResponse::error('RESUME_FAILED', 'Cannot resume WhatsApp connection that is not paused or ambiguous connection.', 400);
        }

        return ApiResponse::success(['message' => 'WhatsApp connection resumed successfully.']);
    }
}
