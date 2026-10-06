<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\KitchenStation;
use App\Services\KitchenStationCredentialService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KitchenStationController extends Controller
{
    public function index(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        return ApiResponse::success(KitchenStation::where('business_id', $business->id)->latest()->get()->map(fn (KitchenStation $station) => $this->stationDto($station))->values());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['name' => 'required|string|max:120']);
        $business = CurrentBusinessResolver::get();
        $station = KitchenStation::create([
            'business_id' => $business->id,
            'name' => trim($validated['name']),
            'created_by' => $request->user()->id,
        ]);

        return ApiResponse::success($this->stationDto($station), [], 201);
    }

    public function generatePairingCode(Request $request, string $station): JsonResponse
    {
        $record = $this->stationForCurrentBusiness($station);
        $code = app(KitchenStationCredentialService::class)->generatePairingCode($record);

        return ApiResponse::success([
            'station' => $this->stationDto($record->fresh()),
            'pairingCode' => $code,
        ]);
    }

    public function revoke(string $station): JsonResponse
    {
        $record = $this->stationForCurrentBusiness($station);
        $record->update([
            'revoked_at' => now(),
            'credential_hash' => null,
            'credential_expires_at' => null,
            'pairing_code_digest' => null,
            'pairing_expires_at' => null,
        ]);

        return ApiResponse::success($this->stationDto($record->fresh()));
    }

    private function stationForCurrentBusiness(string $id): KitchenStation
    {
        return KitchenStation::where('business_id', CurrentBusinessResolver::id())->findOrFail($id);
    }

    private function stationDto(KitchenStation $station): array
    {
        return [
            'id' => $station->id,
            'name' => $station->name,
            'pairedAt' => $station->paired_at?->toISOString(),
            'lastSeenAt' => $station->last_seen_at?->toISOString(),
            'revokedAt' => $station->revoked_at?->toISOString(),
            'pairingExpiresAt' => $station->pairing_expires_at?->toISOString(),
        ];
    }
}
