<?php

namespace App\Domain\AI\DTOs;

class CatalogEvidence
{
    /**
     * @param string $businessId
     * @param array<string, array<string, mixed>> $items Keyed by normalized item name
     * @param array<string, array<string, mixed>> $deals Keyed by normalized deal name
     * @param array<int, string> $categories
     * @param array<int, array<string, mixed>> $toolTraces
     * @param bool $toolFailed
     * @param string|null $toolErrorMessage
     */
    public function __construct(
        public readonly string $businessId,
        public readonly array $items = [],
        public readonly array $deals = [],
        public readonly array $categories = [],
        public readonly array $toolTraces = [],
        public readonly bool $toolFailed = false,
        public readonly ?string $toolErrorMessage = null,
        public readonly bool $hasFlyerImages = false,
    ) {}

    public function hasCatalog(): bool
    {
        return ! empty($this->items) || ! empty($this->deals) || $this->hasFlyerImages;
    }

    public function findItem(string $name): ?array
    {
        $norm = self::normalizeName($name);
        if (isset($this->items[$norm])) {
            return $this->items[$norm];
        }

        // 1. Exact alias match
        foreach ($this->items as $item) {
            foreach (($item['aliases'] ?? []) as $alias) {
                if (self::normalizeName((string) $alias) === $norm) {
                    return $item;
                }
            }
        }

        // 2. Multi-word phrase or specific substring match
        $stopWords = ['plate', 'deal', 'dish', 'item', 'food', 'half', 'full', 'special', 'regular', 'extra'];
        if (mb_strlen($norm) >= 4 && ! in_array($norm, $stopWords, true)) {
            foreach ($this->items as $itemNorm => $item) {
                if (str_contains($norm, $itemNorm) && mb_strlen($itemNorm) >= 4 && ! in_array($itemNorm, $stopWords, true)) {
                    return $item;
                }
                if (str_contains($itemNorm, $norm)) {
                    return $item;
                }
            }
        }

        return null;
    }

    public function findDeal(string $name): ?array
    {
        $norm = self::normalizeName($name);
        if (isset($this->deals[$norm])) {
            return $this->deals[$norm];
        }

        // 1. Exact alias match
        foreach ($this->deals as $deal) {
            foreach (($deal['aliases'] ?? []) as $alias) {
                if (self::normalizeName((string) $alias) === $norm) {
                    return $deal;
                }
            }
        }

        // 2. Specific substring match
        $stopWords = ['deal', 'combo', 'offer', 'package', 'discount', 'special'];
        if (mb_strlen($norm) >= 4 && ! in_array($norm, $stopWords, true)) {
            foreach ($this->deals as $dealNorm => $deal) {
                if (str_contains($norm, $dealNorm) && mb_strlen($dealNorm) >= 4 && ! in_array($dealNorm, $stopWords, true)) {
                    return $deal;
                }
                if (str_contains($dealNorm, $norm)) {
                    return $deal;
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAvailableItems(?string $category = null): array
    {
        return array_values(array_filter($this->items, function ($item) use ($category) {
            if (empty($item['is_available'])) {
                return false;
            }
            if ($category !== null && strtolower((string) ($item['category'] ?? '')) !== strtolower($category)) {
                return false;
            }

            return true;
        }));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getUnavailableItems(): array
    {
        return array_values(array_filter($this->items, fn ($i) => empty($i['is_available'])));
    }

    public static function normalizeName(string $name): string
    {
        return trim(strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $name)));
    }
}
