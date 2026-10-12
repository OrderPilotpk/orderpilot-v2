<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Restaurant\Services\KitchenTicketTransformer;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Http\Controllers\Controller;
use App\Models\KitchenStation;
use App\Models\RestaurantOrder;
use App\Services\KitchenStationCredentialService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class KdsController extends Controller
{
    public function pair(Request $request): JsonResponse
    {
        $validated = $request->validate(['pairingCode' => 'required|string|max:32']);

        try {
            $result = app(KitchenStationCredentialService::class)->pair($validated['pairingCode']);
        } catch (InvalidArgumentException) {
            return ApiResponse::error('INVALID_PAIRING_CODE', 'Unable to pair this kitchen display.', 422);
        }

        $station = $result['station'];
        $response = ApiResponse::success($this->sessionDto($station));
        $secure = app()->environment(['production', 'staging']);

        return $response->withCookie(cookie(
            'orderpilot_kds_token', $result['credential'], KitchenStationCredentialService::CREDENTIAL_TTL_DAYS * 24 * 60,
            '/api/v1/kds', null, $secure, true, false, 'lax'
        ));
    }

    public function session(Request $request): JsonResponse
    {
        return ApiResponse::success($this->sessionDto($this->station($request)));
    }

    public function orders(Request $request): JsonResponse
    {
        $station = $this->station($request);
        $orders = RestaurantOrder::where('business_id', $station->business_id)
            ->where('is_test', false)
            ->whereIn('status', ['confirmed', 'preparing', 'ready'])
            ->whereNull('kitchen_handed_off_at')
            ->where(function ($query) {
                $query->whereNotIn('payment_status', ['awaiting_receipt', 'verification_pending', 'rejected'])
                    ->orWhereNull('payment_status');
            })
            ->with('items')
            ->orderBy('placed_at')
            ->orderBy('created_at')
            ->get();

        $transformer = app(KitchenTicketTransformer::class);
        return ApiResponse::success($orders->map(fn (RestaurantOrder $order) => $transformer->transform($order))->values());
    }

    public function startPreparing(Request $request, string $id): JsonResponse
    {
        return $this->advance($request, $id, 'startPreparing');
    }

    public function markReady(Request $request, string $id): JsonResponse
    {
        return $this->advance($request, $id, 'markReady');
    }

    private function advance(Request $request, string $id, string $method): JsonResponse
    {
        $station = $this->station($request);
        $order = RestaurantOrder::where('business_id', $station->business_id)->findOrFail($id);

        try {
            $updated = app(RestaurantOrderActionService::class)->{$method}($order, null, $station);
        } catch (InvalidArgumentException $exception) {
            return ApiResponse::error('INVALID_STATUS', $exception->getMessage(), 422);
        }

        return ApiResponse::success(app(KitchenTicketTransformer::class)->transform($updated));
    }

    private function station(Request $request): KitchenStation
    {
        return $request->attributes->get('kitchen_station');
    }

    private function sessionDto(KitchenStation $station): array
    {
        return [
            'station' => ['id' => $station->id, 'name' => $station->name, 'active' => $station->revoked_at === null],
            'business' => ['id' => $station->business->id, 'name' => $station->business->name],
        ];
    }
}
