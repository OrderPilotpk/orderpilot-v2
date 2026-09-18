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
        if (!$baileysEnabled) {
            $qrCode = null;
            if ($conn->transport === 'baileys' && $status !== 'connected') {
                $status = 'disconnected';
            }
        }

        if (!$metaEnabled && $conn->transport === 'meta_cloud' && $status !== 'connected') {
            $status = 'disconnected';
        }

        if (!$baileysEnabled && !$metaEnabled && $status !== 'connected') {
            $status = 'disconnected';
            $qrCode = null;
        }

        return ApiResponse::success([
            'status' => $status,
            'transport' => $conn->transport ?? 'baileys',
            'coex_enabled' => (bool) $conn->coex_enabled,
            'coex_status' => $conn->coex_status,
            'meta_waba_id' => $conn->meta_waba_id,
            'meta_phone_number_id' => $conn->meta_phone_number_id,
            'phone' => $conn->status === 'connected' ? ($conn->display_phone_number ?? ($conn->transport === 'baileys' ? $conn->phone_number_id : null)) : null,
            'display_phone_number' => $conn->display_phone_number,
            'phone_number_id' => $conn->phone_number_id ?? $conn->meta_phone_number_id,
            'qr_code' => $qrCode,
            'connected_at' => $conn->connected_at?->toISOString() ?? $conn->last_connected_at?->toISOString(),
            'last_seen_at' => $conn->last_seen_at?->toISOString(),
            'session_id' => $conn->session_id,
            'features' => [
                'baileys_gateway' => $baileysEnabled,
                'meta_cloud_api' => $metaEnabled,
            ],
        ]);
    }

    public function connect(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (!$business->hasFeature('baileys_gateway')) {
            return ApiResponse::error('FEATURE_DISABLED', 'Baileys Web Gateway is not enabled for this workspace. Please contact administrator.', 403);
        }
        $result = $this->whatsAppService->connect($business);

        return ApiResponse::success($result);
    }

    public function qr(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (!$business->hasFeature('baileys_gateway')) {
            return ApiResponse::error('FEATURE_DISABLED', 'Baileys Web Gateway is not enabled for this workspace.', 403);
        }
        $qr = $this->whatsAppService->getQr($business);

        return ApiResponse::success(['qr_code' => $qr]);
    }

    public function reconnect(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (!$business->hasFeature('baileys_gateway')) {
            return ApiResponse::error('FEATURE_DISABLED', 'Baileys Web Gateway is not enabled for this workspace.', 403);
        }
        $result = $this->whatsAppService->reconnect($business);

        return ApiResponse::success($result);
    }

    public function disconnect(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $this->whatsAppService->disconnect($business);

        return ApiResponse::success(['message' => 'WhatsApp disconnected successfully.']);
    }
}
