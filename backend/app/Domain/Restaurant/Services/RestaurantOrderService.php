<?php

namespace App\Domain\Restaurant\Services;

use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RestaurantOrderService
{
    public function __construct(
        private readonly RestaurantCartService $cartService
    ) {}

    /**
     * Create an order atomically from the customer's canonical active cart.
     */
    public function createFromCart(
        string $businessId,
        string $conversationId,
        array $params = [],
        ?string $idempotencyKey = null
    ): array {
        // 1. Check Idempotency Key first
        if (!empty($idempotencyKey)) {
            $existingOrder = RestaurantOrder::where('business_id', $businessId)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items'])
                ->first();

            if ($existingOrder) {
                return $this->formatForAi($existingOrder, true);
            }
        }

        return DB::transaction(function () use ($businessId, $conversationId, $params, $idempotencyKey) {
            // 2. Lock active cart for update
            $cart = Cart::where('business_id', $businessId)
                ->where('conversation_id', $conversationId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (!$cart) {
                throw new \InvalidArgumentException("No active cart found for this conversation.");
            }

            // 3. Save customer address if supplied and recalculate totals with delivery location
            $cart->loadMissing(['customer', 'business', 'conversation']);
            $deliveryAddress = $params['delivery_address'] 
                ?? $params['area'] 
                ?? ($cart->conversation?->metadata['delivery_address'] ?? null)
                ?? $cart->customer?->notes;
            
            if (!empty($params['delivery_address']) && $cart->customer) {
                $cart->customer->update(['notes' => $params['delivery_address']]);
            }

            $this->cartService->recalculateTotals($cart, $deliveryAddress);
            $cart->refresh();
            $cart->loadMissing(['items.menuItem', 'items.deal']);

            if ($cart->items->isEmpty()) {
                throw new \InvalidArgumentException("Cannot create an order with an empty cart.");
            }

            // 4. Validate all items remain available
            foreach ($cart->items as $cartItem) {
                if ($cartItem->menu_deal_id) {
                    if (!$cartItem->deal || !$cartItem->deal->is_available) {
                        throw new \InvalidArgumentException("Deal '{$cartItem->item_name_snapshot}' is no longer available.");
                    }
                } else {
                    if (!$cartItem->menuItem || !$cartItem->menuItem->is_available) {
                        throw new \InvalidArgumentException("Item '{$cartItem->item_name_snapshot}' is no longer available.");
                    }
                }
            }

            // 5. Generate human-readable Order Number (e.g. OP-8392)
            $count = RestaurantOrder::where('business_id', $businessId)->count() + 1;
            $orderNumber = 'OP-' . str_pad((string) $count, 4, '0', STR_PAD_LEFT);

            // 6. Determine order status & payment status based on payment method
            $rawMethod = $params['payment_method'] ?? 'cod';
            $paymentMethod = PaymentMethodResolver::resolve($rawMethod) ?? strtolower($rawMethod);
            $isManualOnline = in_array($paymentMethod, ['jazzcash', 'easypaisa', 'bank_transfer'], true);

            $business = Business::find($businessId);
            $paymentSettings = $business?->metadata['payment_settings'] ?? [];
            $receiptRequired = array_key_exists('receipt_required', $paymentSettings) 
                ? (bool)$paymentSettings['receipt_required'] 
                : true;

            $isAwaitingReceipt = $isManualOnline && $receiptRequired;

            // Every new order starts in 'new' status. Operator actions later move new -> confirmed.
            $orderStatus = 'new';
            $paymentStatus = $isAwaitingReceipt ? 'awaiting_receipt' : 'pending';

            // Create Restaurant Order
            $order = RestaurantOrder::create([
                'business_id' => $businessId,
                'order_number' => $orderNumber,
                'customer_id' => $cart->customer_id,
                'conversation_id' => $conversationId,
                'status' => $orderStatus,
                'fulfillment_type' => $params['fulfillment_type'] ?? 'delivery',
                'delivery_address' => $params['delivery_address'] ?? $cart->customer?->address,
                'area' => $params['area'] ?? $cart->customer?->area,
                'subtotal' => $cart->subtotal,
                'delivery_fee' => $cart->delivery_fee,
                'discount' => $cart->discount,
                'total' => $cart->total,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'source' => 'whatsapp_ai',
                'idempotency_key' => $idempotencyKey,
                'notes' => $params['notes'] ?? null,
                'placed_at' => now(),
            ]);

            // 7. Create Snapshot Order Items
            foreach ($cart->items as $cartItem) {
                RestaurantOrderItem::create([
                    'restaurant_order_id' => $order->id,
                    'menu_item_id' => $cartItem->menu_item_id,
                    'menu_deal_id' => $cartItem->menu_deal_id,
                    'item_name_snapshot' => $cartItem->item_name_snapshot,
                    'unit_price' => $cartItem->unit_price,
                    'quantity' => $cartItem->quantity,
                    'variant_name_snapshot' => $cartItem->variant_name_snapshot,
                    'variant_price_adjustment' => $cartItem->variant_price_adjustment,
                    'add_ons_snapshot' => $cartItem->add_ons_snapshot,
                    'deal_snapshot' => $cartItem->deal_snapshot,
                    'special_instructions' => $cartItem->special_instructions,
                    'line_total' => $cartItem->line_total,
                ]);
            }

            // 8. Convert Cart
            $cart->update(['status' => 'converted']);

            // 9. Update Customer stats
            if ($cart->customer) {
                $cart->customer->increment('total_orders');
                $cart->customer->increment('total_spend', $order->total);
                $cart->customer->update(['last_active_at' => now()]);
            }

            return $this->formatForAi($order, false);
        });
    }

    /**
     * Format order into clean structure for AI reply.
     */
    public function formatForAi(RestaurantOrder $order, bool $isDuplicate = false): array
    {
        $order->loadMissing(['items', 'business']);

        $items = $order->items->map(function (RestaurantOrderItem $item) {
            $dealDetails = !empty($item->deal_snapshot) ? [
                'deal_id' => $item->deal_snapshot['deal_id'] ?? $item->menu_deal_id,
                'deal_name' => $item->deal_snapshot['deal_name'] ?? $item->item_name_snapshot,
                'included_items' => $item->deal_snapshot['included_items'] ?? null,
                'selections' => $item->deal_snapshot['selections'] ?? null,
            ] : null;

            return [
                'name' => $item->item_name_snapshot,
                'variant' => $item->variant_name_snapshot,
                'is_deal' => !empty($item->menu_deal_id),
                'deal_details' => $dealDetails,
                'quantity' => (int) $item->quantity,
                'line_total' => (float) $item->line_total,
            ];
        })->values()->all();

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_method' => $order->payment_method,
            'payment_status' => $order->payment_status,
            'delivery_address' => $order->delivery_address,
            'requires_receipt' => $order->payment_status === 'awaiting_receipt',
            'fulfillment_type' => $order->fulfillment_type,
            'currency' => $order->business?->currency ?? 'PKR',
            'items_count' => count($items),
            'items' => $items,
            'subtotal' => (float) $order->subtotal,
            'delivery_fee' => (float) $order->delivery_fee,
            'total' => (float) $order->total,
            'placed_at' => $order->placed_at?->toIso8601String(),
            'is_replay' => $isDuplicate,
            'instructions' => $order->payment_status === 'awaiting_receipt'
                ? "Order {$order->order_number} has been placed in pending state. Payment method is {$order->payment_method}. Provide account details to customer and instruct: 'Payment ke baad receipt/screenshot bhej dein. Payment verify hone ke baad order confirm hoga.' Do NOT say the order is confirmed."
                : "Order {$order->order_number} has been placed with Cash on Delivery. Total bill is {$order->total} PKR. State that order has been received.",
        ];
    }
}
