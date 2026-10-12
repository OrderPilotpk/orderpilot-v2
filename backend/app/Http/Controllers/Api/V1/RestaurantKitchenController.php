<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\KitchenTicketTransformer;
use App\Http\Controllers\Controller;
use App\Models\RestaurantOrder;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RestaurantKitchenController extends Controller
{
    public function __construct(private readonly KitchenTicketTransformer $ticketTransformer)
    {
    }
    /**
     * Get minimal Kitchen tickets for food preparation.
     * GET /api/v1/restaurant/kitchen/orders
     */
    public function index(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();

        $orders = RestaurantOrder::where('business_id', $business->id)
            ->where('is_test', false)
            ->whereIn('status', ['confirmed', 'preparing', 'ready'])
            ->whereNull('kitchen_handed_off_at')
            ->where(function ($q) {
                $q->whereNotIn('payment_status', ['awaiting_receipt', 'verification_pending', 'rejected'])
                    ->orWhereNull('payment_status');
            })
            ->with(['items'])
            ->orderBy('placed_at', 'asc')
            ->orderBy('created_at', 'asc')
            ->get();

        $tickets = $orders->map(fn (RestaurantOrder $order) => $this->kitchenDto($order))->values()->all();

        return ApiResponse::success($tickets);
    }

    /**
     * Transform RestaurantOrder to least-privilege Kitchen DTO without sensitive PII or financial totals.
     */
    public function kitchenDto(RestaurantOrder $order): array
    {
        return $this->ticketTransformer->transform($order);
    }
}
