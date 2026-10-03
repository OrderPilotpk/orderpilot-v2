<?php

namespace App\Domain\CommercialBilling;

use App\Models\RestaurantOrder;

final class OrderFinancialReconciliationService
{
    /** @return array{consistent: bool, reason: ?string, breakdown: array<string, int|string>} */
    public function reconcile(RestaurantOrder $order): array
    {
        $items = (int) $order->items->sum(fn ($item): int => CommercialMoney::toMinor($item->getRawOriginal('line_total')));
        $subtotal = CommercialMoney::toMinor($order->getRawOriginal('subtotal') ?? '0');
        $delivery = CommercialMoney::toMinor($order->getRawOriginal('delivery_fee') ?? '0');
        $discount = CommercialMoney::toMinor($order->getRawOriginal('discount') ?? '0');
        $total = CommercialMoney::toMinor($order->getRawOriginal('total') ?? '0');
        $fulfillment = strtolower((string) ($order->fulfillment_type ?? ''));
        $expectedTotal = $subtotal + $delivery - $discount;
        $reason = null;

        if (min($items, $subtotal, $delivery, $discount, $total) < 0) {
            $reason = 'negative_financial_value';
        } elseif ($items !== $subtotal) {
            $reason = 'item_subtotal_mismatch';
        } elseif ($discount > $subtotal + $delivery) {
            $reason = 'discount_exceeds_base';
        } elseif (in_array($fulfillment, ['pickup', 'dine_in'], true) && $delivery !== 0) {
            $reason = 'non_delivery_order_has_delivery_fee';
        } elseif ($total !== $expectedTotal) {
            $reason = 'order_total_mismatch';
        }

        return [
            'consistent' => $reason === null,
            'reason' => $reason,
            'breakdown' => [
                'items_minor' => $items,
                'subtotal_minor' => $subtotal,
                'delivery_minor' => $delivery,
                'discount_minor' => $discount,
                'expected_total_minor' => $expectedTotal,
                'order_total_minor' => $total,
                'fulfillment_type' => $fulfillment,
            ],
        ];
    }
}
