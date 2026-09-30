<?php

namespace App\Domain\CommercialBilling;

use App\Models\RestaurantOrder;
use InvalidArgumentException;

final class EligibleOrderValueCalculator
{
    /** @return array{order_value_minor: int, eligible_value_minor: int, breakdown: array<string, mixed>} */
    public function calculate(RestaurantOrder $order, array $policy): array
    {
        $itemsMinor = 0;
        $itemBreakdown = [];
        foreach ($order->items as $item) {
            $line = CommercialMoney::toMinor($item->getRawOriginal('line_total'));
            $itemsMinor += $line;
            $itemBreakdown[] = ['id' => (string) $item->id, 'line_total_minor' => $line];
        }

        $deliveryMinor = CommercialMoney::toMinor($order->getRawOriginal('delivery_fee') ?? '0');
        $discountMinor = CommercialMoney::toMinor($order->getRawOriginal('discount') ?? '0');
        $orderValueMinor = CommercialMoney::toMinor($order->getRawOriginal('total') ?? '0');
        $components = $policy['eligible_value_components'] ?? [];
        $baseMinor = 0;

        if (in_array('items', $components, true)) {
            $baseMinor += $itemsMinor;
        }
        if (in_array('delivery', $components, true)) {
            $baseMinor += $deliveryMinor;
        }
        if (in_array('total', $components, true)) {
            $baseMinor = $orderValueMinor;
        }

        $eligibleMinor = ($policy['discount_treatment'] ?? '') === 'after_discount'
            ? max(0, $baseMinor - $discountMinor)
            : $baseMinor;

        return [
            'order_value_minor' => $orderValueMinor,
            'eligible_value_minor' => $eligibleMinor,
            'breakdown' => [
                'components' => array_values($components),
                'discount_treatment' => $policy['discount_treatment'] ?? null,
                'items_minor' => $itemsMinor,
                'item_lines' => $itemBreakdown,
                'delivery_minor' => $deliveryMinor,
                'discount_minor' => $discountMinor,
                'order_total_minor' => $orderValueMinor,
                'eligible_value_minor' => $eligibleMinor,
            ],
        ];
    }
}
