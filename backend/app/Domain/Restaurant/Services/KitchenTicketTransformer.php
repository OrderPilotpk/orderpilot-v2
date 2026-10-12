<?php

namespace App\Domain\Restaurant\Services;

use App\Models\RestaurantOrder;

class KitchenTicketTransformer
{
    /** Transform an order to the existing least-privilege kitchen ticket DTO. */
    public function transform(RestaurantOrder $order): array
    {
        $items = $order->items->map(function ($item) {
            return [
                'id' => $item->id,
                'name' => $item->item_name_snapshot,
                'quantity' => (int) $item->quantity,
                'variant' => $item->variant_name_snapshot,
                'addOns' => $item->add_ons_snapshot ?? [],
                'dealComponents' => $this->dealComponents($item->deal_snapshot ?? []),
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
            'placedAt' => $order->placed_at?->toISOString() ?? $order->created_at?->toISOString(),
            'createdAt' => $order->created_at?->toISOString() ?? now()->toISOString(),
            'kitchenHandedOffAt' => $order->kitchen_handed_off_at?->toISOString(),
            'orderNote' => $order->notes,
            'items' => $items,
        ];
    }

    /** Normalize current and legacy deal snapshots into the kitchen DTO. */
    private function dealComponents(array $snapshot): array
    {
        if (isset($snapshot['items']) && is_array($snapshot['items'])) {
            return array_values($snapshot['items']);
        }

        $components = [];
        foreach (array_filter(array_map('trim', explode(',', (string) ($snapshot['included_items'] ?? '')))) as $component) {
            if (preg_match('/^(\d+)x\s+(.+)$/i', $component, $matches)) {
                $components[] = ['quantity' => (int) $matches[1], 'name' => $matches[2]];
            } else {
                $components[] = ['quantity' => 1, 'name' => $component];
            }
        }

        return $components;
    }
}
