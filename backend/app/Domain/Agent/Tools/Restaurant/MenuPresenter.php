<?php

namespace App\Domain\Agent\Tools\Restaurant;

/**
 * Reduces catalog service rows to customer-safe facts plus the opaque IDs that
 * order tools require. No storage paths or legacy prompt instructions, and only
 * available variants and add-ons.
 */
final class MenuPresenter
{
    /** @param  array<string, mixed>  $item */
    public static function item(array $item): array
    {
        return array_filter([
            'item_id' => $item['id'] ?? null,
            'name' => $item['name'] ?? null,
            'category' => $item['category'] ?? null,
            'description' => ($item['description'] ?? '') !== '' ? $item['description'] : null,
            'price' => $item['price'] ?? null,
            'available' => (bool) ($item['is_available'] ?? true),
            'ingredients' => ($item['ingredients'] ?? null) ?: null,
            'dietary_type' => $item['dietary_type'] ?? null,
            'spice_level' => $item['spice_level'] ?? null,
            'serving_size' => $item['serving_size'] ?? null,
            'sizes_or_variants' => array_values(array_map(
                fn (array $v) => ['variant_id' => $v['id'] ?? null, 'name' => $v['name'], 'price' => $v['price']],
                (array) ($item['variants'] ?? [])
            )) ?: null,
            'add_ons' => array_values(array_map(
                fn (array $a) => ['add_on_id' => $a['id'] ?? null, 'name' => $a['name'], 'price' => $a['price']],
                array_filter((array) ($item['add_ons'] ?? []), fn (array $a) => (bool) ($a['is_available'] ?? true))
            )) ?: null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Listing form for the general menu: what ordering needs (IDs, sizes, prices),
     * without descriptions or add-on detail, which category browsing returns.
     *
     * @param  array<string, mixed>  $item
     */
    public static function compactItem(array $item): array
    {
        $full = self::item($item);

        return array_filter([
            'item_id' => $full['item_id'] ?? null,
            'name' => $full['name'] ?? null,
            'price' => $full['price'] ?? null,
            'sizes_or_variants' => $full['sizes_or_variants'] ?? null,
            'has_add_ons' => isset($full['add_ons']) ? true : null,
        ], fn ($v) => $v !== null);
    }

    /** @param  array<string, mixed>  $deal */
    public static function compactDeal(array $deal): array
    {
        $full = self::deal($deal);

        return array_filter([
            'deal_id' => $full['deal_id'] ?? null,
            'name' => $full['name'] ?? null,
            'price' => $full['price'] ?? null,
            'includes' => $full['includes'] ?? $full['description'] ?? null,
        ], fn ($v) => $v !== null);
    }

    /** @param  array<string, mixed>  $deal */
    public static function deal(array $deal): array
    {
        return array_filter([
            'deal_id' => $deal['id'] ?? null,
            'name' => $deal['name'] ?? null,
            'price' => $deal['price'] ?? null,
            'original_price' => $deal['original_price'] ?? null,
            'includes' => ($deal['items_included'] ?? '') !== '' ? $deal['items_included'] : null,
            'description' => ($deal['description'] ?? '') !== '' ? $deal['description'] : null,
            'serves' => $deal['serving_label'] ?? (isset($deal['serves_min'], $deal['serves_max']) ? "{$deal['serves_min']}-{$deal['serves_max']}" : null),
        ], fn ($v) => $v !== null);
    }
}
