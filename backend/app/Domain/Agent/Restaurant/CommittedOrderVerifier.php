<?php

namespace App\Domain\Agent\Restaurant;

use App\Models\RestaurantOrder;

/**
 * Compares a just-created order with the confirmation snapshot the customer
 * agreed to, using the fields RestaurantOrderService actually persists. Lines
 * are compared as a multiset, so line order does not matter and equivalent
 * duplicate lines must be matched one for one.
 */
class CommittedOrderVerifier
{
    /** @return array<int, string> Human-readable mismatches; empty when the order matches */
    public function mismatches(RestaurantOrder $order, array $snapshot): array
    {
        $order->loadMissing('items');
        $mismatches = [];

        foreach (['subtotal', 'delivery_fee', 'discount', 'total'] as $field) {
            if (self::money($order->{$field}) !== self::money($snapshot[$field] ?? null)) {
                $mismatches[] = "{$field}: order ".self::money($order->{$field}).', summary '.self::money($snapshot[$field] ?? null);
            }
        }
        foreach (['fulfillment_type', 'payment_method'] as $field) {
            if ((string) $order->{$field} !== (string) ($snapshot[$field] ?? '')) {
                $mismatches[] = "{$field}: order {$order->{$field}}, summary ".($snapshot[$field] ?? 'none');
            }
        }

        if (($snapshot['fulfillment_type'] ?? null) === 'delivery') {
            if (self::text($order->delivery_address) !== self::text($snapshot['delivery_address'] ?? null)) {
                $mismatches[] = 'delivery_address differs';
            }
            $area = $snapshot['delivery']['area'] ?? null;
            if ($area !== null && self::text($order->area) !== self::text($area)) {
                $mismatches[] = 'delivery area differs';
            }
        }

        $orderLines = $order->items->map(fn ($item) => self::key(
            $item->menu_deal_id ? 'deal' : 'item',
            $item->menu_deal_id ?? $item->menu_item_id,
            $item->variant_name_snapshot,
            $item->quantity,
            $item->unit_price,
            $item->line_total,
            array_map(fn ($a) => [$a['id'] ?? null, $a['quantity'] ?? 1, $a['price'] ?? 0], (array) ($item->add_ons_snapshot ?? [])),
            $item->special_instructions,
        ))->all();

        $summaryLines = array_map(fn (array $line) => self::key(
            ! empty($line['deal_id']) ? 'deal' : 'item',
            ! empty($line['deal_id']) ? $line['deal_id'] : ($line['menu_item_id'] ?? null),
            $line['variant'] ?? null,
            $line['quantity'] ?? null,
            $line['unit_price'] ?? null,
            $line['line_total'] ?? null,
            array_map(fn ($a) => [$a['add_on_id'] ?? null, $a['quantity'] ?? 1, $a['price'] ?? 0], (array) ($line['add_ons'] ?? [])),
            $line['notes'] ?? null,
        ), (array) ($snapshot['lines'] ?? []));

        sort($orderLines);
        sort($summaryLines);
        if ($orderLines !== $summaryLines) {
            $mismatches[] = 'order lines differ from the confirmed summary ('.count($orderLines).' committed, '.count($summaryLines).' confirmed)';
        }

        return $mismatches;
    }

    /** Canonical, order-independent representation of one line. */
    private static function key(string $kind, mixed $id, mixed $variant, mixed $quantity, mixed $unitPrice, mixed $lineTotal, array $addOns, mixed $notes): string
    {
        $addOns = array_map(fn (array $a) => [(string) $a[0], (int) $a[1], self::money($a[2])], $addOns);
        sort($addOns);

        return json_encode([
            $kind,
            (string) $id,
            self::text($variant),
            (int) $quantity,
            self::money($unitPrice),
            self::money($lineTotal),
            $addOns,
            self::text($notes),
        ], JSON_THROW_ON_ERROR);
    }

    private static function money(mixed $value): ?string
    {
        return $value === null ? null : number_format(round((float) $value, 2), 2, '.', '');
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
