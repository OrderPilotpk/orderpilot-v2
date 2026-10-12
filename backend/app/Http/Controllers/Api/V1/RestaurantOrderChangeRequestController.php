<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\RestaurantOrderChangeRequestService;
use App\Http\Controllers\Controller;
use App\Models\RestaurantOrderChangeRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RestaurantOrderChangeRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();

        return ApiResponse::success(app(RestaurantOrderChangeRequestService::class)->activeForBusiness($business)->map(fn ($x) => $this->dto($x, true))->values()->all());
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->dto(app(RestaurantOrderChangeRequestService::class)->acknowledge($this->find($request, $id), $request->user()), true));
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['rejection_reason' => 'required|string|min:3|max:300']);

        return ApiResponse::success($this->dto(app(RestaurantOrderChangeRequestService::class)->reject($this->find($request, $id), $request->user(), trim($d['rejection_reason'])), true));
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['resolution_note' => 'nullable|string|max:300']);

        return ApiResponse::success($this->dto(app(RestaurantOrderChangeRequestService::class)->resolve($this->find($request, $id), $request->user(), isset($d['resolution_note']) ? trim($d['resolution_note']) : null), true));
    }

    private function find(Request $r, string $id)
    {
        $b = $r->attributes->get('business') ?? CurrentBusinessResolver::get();

        return RestaurantOrderChangeRequest::withoutGlobalScopes()->where('business_id', $b->id)->findOrFail($id);
    }

    public function dto(RestaurantOrderChangeRequest $x, bool $staff = false): array
    {
        $d = ['id' => $x->id, 'orderId' => $x->restaurant_order_id, 'type' => $x->type, 'status' => $x->status, 'reasonCode' => $x->reason_code, 'customerNote' => $x->customer_note, 'requestedAt' => $x->requested_at?->toIso8601String(), 'acknowledgedAt' => $x->acknowledged_at?->toIso8601String(), 'rejectedAt' => $x->rejected_at?->toIso8601String(), 'rejectionReason' => $x->rejection_reason, 'resolvedAt' => $x->resolved_at?->toIso8601String(), 'resolutionNote' => $x->resolution_note];
        if ($staff) {
            $d['tableNumber'] = $x->tableSession?->table_number;
            $d['orderNumber'] = $x->order?->order_number;
            $d['orderStatus'] = $x->order?->status;
        }

return $d;
    }
}
