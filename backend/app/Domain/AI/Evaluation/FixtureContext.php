<?php

namespace App\Domain\AI\Evaluation;

use App\Models\Business;
use App\Models\Conversation;

/**
 * The seeded tenant plus an independent copy of its catalog prices, used by the
 * scorer to verify backend totals without trusting the pricing code under test.
 */
final class FixtureContext
{
    /**
     * @param  array{items: array<string, array{name: string, price: float, variants: array<string, float>, add_ons: array<string, float>}>, deals: array<string, float>}  $catalog
     * @param  array<int, float>  $deliveryFees  Every fee the tenant may legitimately charge
     */
    public function __construct(
        public readonly Business $business,
        public readonly Conversation $conversation,
        public readonly array $catalog,
        public readonly array $deliveryFees,
    ) {}

    public static function key(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    public function expectedUnitPrice(string $itemName, ?string $variantName): ?float
    {
        $item = $this->catalog['items'][self::key($itemName)] ?? null;
        if ($item === null) {
            return $this->catalog['deals'][self::key($itemName)] ?? null;
        }

        if ($variantName !== null && $variantName !== '') {
            return $item['variants'][self::key($variantName)] ?? null;
        }

        return $item['price'];
    }

    public function expectedAddOnPrice(string $itemName, string $addOnName): ?float
    {
        return $this->catalog['items'][self::key($itemName)]['add_ons'][self::key($addOnName)] ?? null;
    }
}
