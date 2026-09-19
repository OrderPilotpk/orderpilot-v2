<?php

namespace App\Domain\AI\Services;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\RestaurantOrder;
use App\Services\BusinessOperatingHoursService;

class ConversationStateSnapshotService
{
    public function __construct(
        private readonly BusinessOperatingHoursService $operatingHoursService = new BusinessOperatingHoursService(),
        private readonly EffectiveCapabilitiesResolver $capabilitiesResolver = new EffectiveCapabilitiesResolver(),
        private readonly RestaurantCartService $cartService = new RestaurantCartService()
    ) {}

    /**
     * Build an authoritative real-time snapshot of conversation and domain state.
     */
    public function capture(Business $business, Conversation $conversation): array
    {
        return $this->buildSnapshot($business, $conversation);
    }

    /**
     * Build an authoritative real-time snapshot of conversation and domain state.
     */
    public function buildSnapshot(Business $business, Conversation $conversation): array
    {
        $conversation->loadMissing('customer');
        $customer = $conversation->customer;

        // 1. Delivery location state from customer model & conversation metadata
        $savedAddress = $customer?->delivery_address
            ?? $customer?->address
            ?? ($conversation->metadata['delivery_address'] ?? null);

        $savedArea = $customer?->delivery_area
            ?? $customer?->area
            ?? ($conversation->metadata['area'] ?? null);


        $hasSavedAddress = !empty($savedAddress);

        // 2. Active Cart State
        $cart = Cart::where('business_id', $business->id)
            ->where('conversation_id', $conversation->id)
            ->where('status', 'active')
            ->with(['items.menuItem', 'items.deal'])
            ->first();

        $cartState = null;
        if ($cart && $cart->items->isNotEmpty()) {
            $formattedCart = $this->cartService->formatForAi($cart);
            $cartState = [
                'cart_id' => (string) $cart->id,
                'status' => $cart->status,
                'version' => (int) $cart->version,
                'items_count' => count($formattedCart['items'] ?? []),
                'items' => $formattedCart['items'] ?? [],
                'subtotal' => (float) $cart->subtotal,
                'delivery_fee' => (float) $cart->delivery_fee,
                'discount' => (float) $cart->discount,
                'total' => (float) $cart->total,
            ];
        }

        // 3. Current Active / Latest Order
        $latestOrder = RestaurantOrder::where('business_id', $business->id)
            ->where(function ($q) use ($conversation, $customer) {
                $q->where('conversation_id', $conversation->id);
                if ($customer) {
                    $q->orWhere('customer_id', $customer->id);
                }
            })
            ->latest('placed_at')
            ->latest('created_at')
            ->first();

        $orderState = null;
        if ($latestOrder) {
            $orderState = [
                'order_id' => (string) $latestOrder->id,
                'order_number' => $latestOrder->order_number,
                'status' => $latestOrder->status,
                'payment_method' => $latestOrder->payment_method,
                'payment_status' => $latestOrder->payment_status,
                'total' => (float) $latestOrder->total,
                'delivery_address' => $latestOrder->delivery_address,
                'has_payment_receipt' => !empty($latestOrder->payment_receipt_path),
                'placed_at' => $latestOrder->placed_at?->toIso8601String(),
            ];
        }

        // 4. Operating Status
        $operatingStatus = $this->operatingHoursService->resolve($business);

        // 5. Capabilities
        $capabilities = $this->capabilitiesResolver->resolve($business);

        return [
            'conversation_id' => (string) $conversation->id,
            'customer_id' => $customer ? (string) $customer->id : null,
            'customer_name' => $customer?->name ?? 'Customer',
            'customer_phone' => $customer?->phone ?? null,
            'saved_delivery_address' => $savedAddress,
            'saved_delivery_area' => $savedArea,
            'has_saved_delivery_address' => $hasSavedAddress,
            'cart' => $cartState,
            'current_order' => $orderState,
            'operating_status' => $operatingStatus,
            'capabilities' => $capabilities,
        ];
    }
}
