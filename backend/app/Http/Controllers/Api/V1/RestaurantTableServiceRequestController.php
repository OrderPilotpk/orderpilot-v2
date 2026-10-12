<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\RestaurantTableServiceRequestService;
use App\Http\Controllers\Controller;
use App\Models\RestaurantTableServiceRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RestaurantTableServiceRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        $requests = app(RestaurantTableServiceRequestService::class)->activeForBusiness($business);
        return ApiResponse::success($requests->map(fn ($request) => $this->transform($request))->values()->all());
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        $item = RestaurantTableServiceRequest::withoutGlobalScopes()->where('business_id', $business->id)->findOrFail($id);
        return ApiResponse::success($this->transform(app(RestaurantTableServiceRequestService::class)->acknowledge($item, $request->user())));
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        $item = RestaurantTableServiceRequest::withoutGlobalScopes()->where('business_id', $business->id)->findOrFail($id);
        return ApiResponse::success($this->transform(app(RestaurantTableServiceRequestService::class)->resolve($item, $request->user())));
    }

    private function transform(RestaurantTableServiceRequest $request): array
    {
        return ['id' => $request->id, 'tableSessionId' => $request->table_session_id, 'type' => $request->type, 'status' => $request->status, 'reason' => $request->reason,
            'tableNumber' => $request->tableSession?->table_number, 'requestedAt' => $request->requested_at?->toIso8601String(),
            'acknowledgedAt' => $request->acknowledged_at?->toIso8601String(), 'resolvedAt' => $request->resolved_at?->toIso8601String()];
    }
}
