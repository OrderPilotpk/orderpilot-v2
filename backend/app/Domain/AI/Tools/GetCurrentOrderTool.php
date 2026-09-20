<?php

namespace App\Domain\AI\Tools;

use App\Models\RestaurantOrder;

class GetCurrentOrderTool implements AiToolInterface
{
    public function getName(): string
    {
        return 'Get_Current_Order';
    }

    public function getDescription(): string
    {
        return 'Fetch latest restaurant order and payment status for the current customer context. Call this whenever customer asks if order is confirmed, payment is verified, asks order status, or states they have made payment.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'order_number' => [
                    'type' => 'STRING',
                    'description' => 'Optional specific order number (e.g. "OP-0018"). If omitted, the latest order for the current customer/conversation is fetched.',
                ],
            ],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;
        $customerId = $context['customer_id'] ?? null;

        if (!$businessId) {
            return [
                'error' => 'Missing business_id in tool context',
            ];
        }

        $query = RestaurantOrder::where('business_id', $businessId);

        // Secure tenant & customer ownership: customer-facing AI can NEVER query another customer's order
        $query->where(function ($q) use ($conversationId, $customerId) {
            if ($conversationId) {
                $q->where('conversation_id', $conversationId);
            }
            if ($customerId) {
                if ($conversationId) {
                    $q->orWhere('customer_id', $customerId);
                } else {
                    $q->where('customer_id', $customerId);
                }
            }
        });

        $orderNumber = trim((string) ($args['order_number'] ?? ''));
        if (!empty($orderNumber)) {
            $query->where('order_number', $orderNumber);
        }

        /** @var RestaurantOrder|null $order */
        $order = $query->latest('placed_at')->latest('created_at')->first();

        if (!$order) {
            return [
                'found' => false,
                'message' => !empty($orderNumber) ? 'No order found matching your account records.' : 'No current order found.',
            ];
        }

        $order->loadMissing(['items']);

        $items = $order->items->map(function ($item) {
            return [
                'name' => $item->item_name_snapshot,
                'quantity' => (int) $item->quantity,
                'variant' => $item->variant_name_snapshot,
                'variant_adjustment' => (float) $item->variant_price_adjustment,
                'unit_price' => (float) $item->unit_price,
                'add_ons' => $item->add_ons_snapshot ?? [],
                'special_instructions' => $item->special_instructions,
                'line_total' => (float) $item->line_total,
            ];
        })->values()->all();

        return [
            'found' => true,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'fulfillment_type' => $order->fulfillment_type,
            'delivery_address' => $order->delivery_address,
            'delivery_area' => $order->area,
            'saved_delivery_address' => $order->delivery_address,
            'has_delivery_address' => !empty($order->delivery_address),
            'has_payment_receipt' => !empty($order->payment_receipt_path),
            'payment_receipt_present' => !empty($order->payment_receipt_path),
            'subtotal' => (float) $order->subtotal,
            'delivery_fee' => (float) $order->delivery_fee,
            'discount' => (float) $order->discount,
            'total' => (float) $order->total,
            'items_count' => count($items),
            'items' => $items,
            'placed_at' => $order->placed_at?->toIso8601String(),
        ];
    }
}
