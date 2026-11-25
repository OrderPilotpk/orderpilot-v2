<?php

namespace App\Domain\CommercialBilling;

use App\Models\RestaurantOrder;

/**
 * The order value a commission is a percentage of.
 *
 * Basis (the pinned pricing version's `discount_treatment`):
 *  - after_discount (default): what the customer paid. Item lines are their paid line totals and the order-level discount is
 *    subtracted from the eligible base, exactly as before.
 *  - before_discount: the price before deals and discounts. Each item line counts its list total (list_price x quantity, the
 *    deal's original price snapshotted when the order was created) when that is higher than what was paid, otherwise its paid
 *    line total, and the order-level discount is ignored. Orders without a snapshot count exactly their paid lines.
 */
final class EligibleOrderValueCalculator
{
    /** @return array{order_value_minor: int, eligible_value_minor: int, breakdown: array<string, mixed>} */
    public function calculate(RestaurantOrder $order, array $policy): array
    {
        $itemsMinor = 0;
        $listItemsMinor = 0;
        $hasListPrice = false;
        $itemBreakdown = [];
        foreach ($order->items as $item) {
            $line = CommercialMoney::toMinor($item->getRawOriginal('line_total'));
            $itemsMinor += $line;
            $entry = ['id' => (string) $item->id, 'line_total_minor' => $line];

            $listLine = $line;
            $rawList = $item->getRawOriginal('list_price');
            if ($rawList !== null && (int) $item->quantity > 0) {
                $candidate = CommercialMoney::toMinor($rawList) * (int) $item->quantity;
                if ($candidate > $line) {
                    $listLine = $candidate;
                    $hasListPrice = true;
                    $entry['list_total_minor'] = $candidate;
                }
            }
            $listItemsMinor += $listLine;
            $itemBreakdown[] = $entry;
        }

        $deliveryMinor = CommercialMoney::toMinor($order->getRawOriginal('delivery_fee') ?? '0');
        $discountMinor = CommercialMoney::toMinor($order->getRawOriginal('discount') ?? '0');
        $orderValueMinor = CommercialMoney::toMinor($order->getRawOriginal('total') ?? '0');
        $components = $policy['eligible_value_components'] ?? [];

        // What the customer paid, and the same order priced before deals and discounts.
        $paidBase = 0;
        $listBase = 0;
        if (in_array('items', $components, true)) {
            $paidBase += $itemsMinor;
            $listBase += $listItemsMinor;
        }
        if (in_array('delivery', $components, true)) {
            $paidBase += $deliveryMinor;
            $listBase += $deliveryMinor;
        }
        if (in_array('total', $components, true)) {
            $paidBase = $orderValueMinor;
            $listBase = $orderValueMinor + $discountMinor + ($listItemsMinor - $itemsMinor);
        }

        $treatment = $policy['discount_treatment'] ?? '';
        if ($treatment === 'before_discount') {
            $eligibleMinor = $listBase;
        } elseif ($treatment === 'after_discount') {
            $eligibleMinor = max(0, $paidBase - $discountMinor);
        } else {
            $eligibleMinor = $paidBase; // a treatment this calculator does not know charges what was paid, as it always has
        }

        $breakdown = [
            'components' => array_values($components),
            'discount_treatment' => $policy['discount_treatment'] ?? null,
            'items_minor' => $itemsMinor,
            'item_lines' => $itemBreakdown,
            'delivery_minor' => $deliveryMinor,
            'discount_minor' => $discountMinor,
            'order_total_minor' => $orderValueMinor,
            'eligible_value_minor' => $eligibleMinor,
        ];
        if ($hasListPrice || $treatment === 'before_discount') {
            // Both amounts, so a statement can say which one the commission used: the value on what the customer paid (after the order
            // discount) and the value at list prices before deals and discounts.
            $breakdown += [
                'paid_value_minor' => max(0, $paidBase - $discountMinor),
                'list_value_minor' => $listBase,
                'basis' => $treatment,
            ];
        }

        return [
            'order_value_minor' => $orderValueMinor,
            'eligible_value_minor' => $eligibleMinor,
            'breakdown' => $breakdown,
        ];
    }
}
