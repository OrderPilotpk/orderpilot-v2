<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\RestaurantOrder;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RestaurantKitchenController extends Controller
{
    /**
     * Get minimal Kitchen tickets for food preparation.
     * GET /api/v1/restaurant/kitchen/orders
     */
    public function index(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();

        $orders = RestaurantOrder::where('business_id', $business->id)
            ->where('is_test', false)
            ->whereIn('status', ['new', 'pending', 'confirmed', 'preparing', 'ready'])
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
     * Record kitchen handoff (Served / Picked Up / Handed to Rider) for a ready order.
     * POST /api/v1/restaurant/kitchen/orders/{id}/handoff
     */
    public function handoff(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();

        $order = RestaurantOrder::where('business_id', $business->id)->findOrFail($id);

        if ($order->status === 'completed' || $order->status === 'cancelled') {
            return ApiResponse::error('INVALID_STATUS', 'Cannot hand off a completed or cancelled order.', 422);
        }

        if ($order->status !== 'ready') {
            return ApiResponse::error('INVALID_STATUS', 'Only ready orders can be handed off.', 422);
        }

        if ($order->kitchen_handed_off_at !== null) {
            return ApiResponse::success($this->kitchenDto($order));
        }

        $order->update([
            'kitchen_handed_off_at' => now(),
            'kitchen_handed_off_by' => $request->user()?->id,
        ]);

        return ApiResponse::success($this->kitchenDto($order->fresh(['items'])));
    }

    /**
     * Transform RestaurantOrder to least-privilege Kitchen DTO without sensitive PII or financial totals.
     */
    public function kitchenDto(RestaurantOrder $order): array
    {
        $items = $order->items->map(function ($item) {
            return [
                'id' => $item->id,
                'name' => $item->item_name_snapshot,
                'quantity' => (int) $item->quantity,
                'variant' => $item->variant_name_snapshot,
                'addOns' => $item->add_ons_snapshot ?? [],
                'dealComponents' => $item->deal_snapshot['items'] ?? [],
                'specialInstructions' => $item->special_instructions,
            ];
        })->values()->all();

        $source = match (true) {
            in_array($order->source, ['whatsapp_ai', 'whatsapp']) => 'whatsapp',
            $order->source === 'qr_menu' => 'qr_menu',
            $order->source === 'web' => 'web',
            default => 'manual',
        };

        return [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'status' => $order->status,
            'fulfillmentType' => $order->fulfillment_type ?? 'dine_in',
            'tableNumber' => $order->table_number,
            'source' => $source,
            'placedAt' => $order->placed_at ? $order->placed_at->toISOString() : ($order->created_at ? $order->created_at->toISOString() : null),
            'createdAt' => $order->created_at ? $order->created_at->toISOString() : now()->toISOString(),
            'kitchenHandedOffAt' => $order->kitchen_handed_off_at ? $order->kitchen_handed_off_at->toISOString() : null,
            'orderNote' => $order->notes,
            'items' => $items,
        ];
    }
}
