<?php

namespace App\Domain\AI\Services;

final class CheckoutSummaryFacts
{
    /** @return array<int, string> */
    public function missing(string $reply, array $facts): array
    {
        $missing = [];
        $text = mb_strtolower($reply);

        foreach ($facts['items'] ?? [] as $index => $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($name === '' || $quantity < 1 || mb_stripos($text, mb_strtolower($name)) === false) {
                $missing[] = "items.{$index}.name";
                continue;
            }
            $namePattern = preg_quote($name, '/');
            $quantityPattern = preg_quote((string) $quantity, '/');
            if (! preg_match('/(?:\b'.$quantityPattern.'\s*x?\s*.{0,35}'.$namePattern.'|'.$namePattern.'.{0,35}\b'.$quantityPattern.'\b)/iu', $reply)) {
                $missing[] = "items.{$index}.quantity";
            }
            $variant = trim((string) ($item['variant'] ?? ''));
            if ($variant !== '' && mb_stripos($text, mb_strtolower($variant)) === false) {
                $missing[] = "items.{$index}.variant";
            }
            foreach ($item['add_ons'] ?? [] as $addOn) {
                $addOnName = trim((string) (is_array($addOn) ? ($addOn['name'] ?? '') : $addOn));
                if ($addOnName !== '' && mb_stripos($text, mb_strtolower($addOnName)) === false) {
                    $missing[] = "items.{$index}.add_on";
                }
            }
        }

        $amounts = [];
        preg_match_all('/(?:\b(?:PKR|Rs\.?)\s*([\d,]+(?:\.\d{1,2})?)|([\d,]+(?:\.\d{1,2})?)\s*(?:PKR|Rs\.?))/iu', $reply, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $amounts[] = round((float) str_replace(',', '', ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '0')), 2);
        }
        foreach (['subtotal', 'total'] as $field) {
            if (! in_array(round((float) ($facts[$field] ?? 0), 2), $amounts, true)) {
                $missing[] = $field;
            }
        }
        $allowedAmounts = array_map(fn ($field) => round((float) ($facts[$field] ?? 0), 2), ['subtotal', 'total', 'delivery_fee', 'discount']);
        foreach ($facts['items'] ?? [] as $item) {
            foreach (['unit_price', 'line_total'] as $field) {
                if (isset($item[$field])) {
                    $allowedAmounts[] = round((float) $item[$field], 2);
                }
            }
        }
        foreach ($amounts as $amount) {
            if (! in_array($amount, $allowedAmounts, true)) {
                $missing[] = 'unexpected_amount';
                break;
            }
        }
        foreach (['subtotal' => 'subtotal|sub\s*total', 'delivery_fee' => 'delivery\s*(?:fee|charges?)', 'total' => 'total(?:\s*bill)?|bill'] as $field => $label) {
            if (preg_match('/\b(?:'.$label.')\s*(?::|is|hai)?\s*(?:PKR|Rs\.?)\s*([\d,]+(?:\.\d{1,2})?)/iu', $reply, $labeled)
                && round((float) str_replace(',', '', $labeled[1]), 2) !== round((float) ($facts[$field] ?? 0), 2)) {
                $missing[] = $field.'_mismatch';
            }
        }
        if (($facts['fulfillment_type'] ?? 'delivery') === 'delivery') {
            if (! in_array(round((float) ($facts['delivery_fee'] ?? 0), 2), $amounts, true)) {
                $missing[] = 'delivery_fee';
            }
            $address = $this->normalize((string) ($facts['delivery_address'] ?? ''));
            if ($address !== '' && ! str_contains($this->normalize($reply), $address)) {
                $missing[] = 'delivery_address';
            }
        }

        $payment = mb_strtolower(trim((string) ($facts['payment_method'] ?? '')));
        if ($payment !== '' && ! str_contains($text, $payment)
            && ! ($payment === 'cod' && str_contains($text, 'cash on delivery'))) {
            $missing[] = 'payment_method';
        }
        if (! str_contains($reply, '?') && ! str_contains($reply, '؟')) {
            $missing[] = 'confirmation_question';
        }

        return array_values(array_unique($missing));
    }

    private function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text))));
    }
}
