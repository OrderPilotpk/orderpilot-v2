<?php

namespace App\Domain\Agent\Restaurant;

/**
 * Renders the order summary from backend facts only. This exact text is
 * delivered to the customer and is what a confirmation refers to.
 */
class CheckoutSummaryRenderer
{
    public function render(array $snapshot): string
    {
        $currency = $snapshot['currency'] === 'PKR' ? 'Rs' : $snapshot['currency'];
        $money = fn (float $amount) => $currency.' '.number_format($amount, $amount == floor($amount) ? 0 : 2);

        $lines = ['Order summary'];
        foreach ($snapshot['lines'] as $line) {
            $name = $line['name'].($line['variant'] ? " ({$line['variant']})" : '');
            $addOns = array_map(fn ($a) => "{$a['name']} x{$a['quantity']}", $line['add_ons']);
            $lines[] = "- {$line['quantity']} x {$name}".($addOns ? ' + '.implode(', ', $addOns) : '').' = '.$money($line['line_total']);
            if (! empty($line['notes'])) {
                $lines[] = "  Note: {$line['notes']}";
            }
        }

        $lines[] = 'Subtotal: '.$money($snapshot['subtotal']);
        if ($snapshot['discount'] > 0) {
            $lines[] = 'Discount: -'.$money($snapshot['discount']);
        }

        if ($snapshot['fulfillment_type'] === 'delivery') {
            $area = $snapshot['delivery']['area'] ?? null;
            $lines[] = 'Delivery fee'.($area ? " ({$area})" : '').': '.$money((float) $snapshot['delivery_fee']);
            $lines[] = 'Deliver to: '.$snapshot['delivery_address'];
        } else {
            $lines[] = 'Pickup from the restaurant';
        }

        $lines[] = 'Payment: '.($snapshot['payment_method_name'] ?? $snapshot['payment_method']);
        $lines[] = 'Total: '.$money((float) $snapshot['total']);

        return implode("\n", $lines);
    }
}
