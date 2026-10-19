<?php

namespace Tests\Support;

final class CheckoutSummaryFixture
{
    public static function fromFacts(array $facts): string
    {
        $lines = [];
        foreach ($facts['items'] ?? [] as $item) {
            $line = ($item['quantity'] ?? 1).'x '.($item['name'] ?? '');
            if (! empty($item['variant'])) {
                $line .= ' '. $item['variant'];
            }
            foreach ($item['add_ons'] ?? [] as $addOn) {
                $line .= ' '.(is_array($addOn) ? ($addOn['name'] ?? '') : $addOn);
            }
            $lines[] = $line;
        }
        $lines[] = 'Subtotal PKR '.($facts['subtotal'] ?? 0);
        if (($facts['fulfillment_type'] ?? 'delivery') === 'delivery') {
            $lines[] = 'Delivery fee PKR '.($facts['delivery_fee'] ?? 0);
            $lines[] = 'Address '.($facts['delivery_address'] ?? '');
        }
        $lines[] = 'Total PKR '.($facts['total'] ?? 0);
        $lines[] = 'Payment '.($facts['payment_method'] ?? 'cod');
        $lines[] = 'Confirm this order?';

        return implode("\n", $lines);
    }
}
