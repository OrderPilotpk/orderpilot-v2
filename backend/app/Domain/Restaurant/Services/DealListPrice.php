<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuDeal;

/**
 * The price of ONE unit of a deal before the deal reduced it, snapshotted onto the order line as `list_price` when the order is
 * created (RestaurantOrderItem.list_price; the line's list total is list_price x quantity). It is the deal's own original price,
 * or, when the owner left that blank, the sum of the deal's parts at their menu prices. NULL when the deal is not a reduction
 * (no original price, or the parts do not cost more than the deal price), so a line sold at its normal price carries nothing.
 *
 * PAYG commission reads it only when the SuperAdmin chose "before deals and discounts" (EligibleOrderValueCalculator).
 */
final class DealListPrice
{
    public static function unit(?MenuDeal $deal, float $paidUnitPrice): ?float
    {
        if ($deal === null) {
            return null;
        }
        $original = (float) ($deal->original_price ?? 0);
        if ($original <= 0) {
            $original = self::partsTotal($deal);
        }

        return $original > $paidUnitPrice + 0.004 ? round($original, 2) : null;
    }

    private static function partsTotal(MenuDeal $deal): float
    {
        $deal->loadMissing(['items.menuItem', 'items.variant']);
        $total = 0.0;
        foreach ($deal->items as $part) {
            $price = (float) ($part->menuItem?->price ?? 0);
            if ($part->variant) {
                if ($part->variant->price_override !== null && (float) $part->variant->price_override > 0) {
                    $price = (float) $part->variant->price_override;
                }
                $price += (float) ($part->variant->price_adjustment ?? 0);
            }
            $total += $price * max(1, (int) ($part->quantity ?? 1));
        }

        return $total;
    }
}
