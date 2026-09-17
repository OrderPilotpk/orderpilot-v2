<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use Illuminate\Support\Facades\DB;

class MenuDealService
{
    /**
     * Get all deals for a business grouped with bundled items.
     */
    public function getDeals(string $businessId): array
    {
        $deals = MenuDeal::where('business_id', $businessId)
            ->with(['items.menuItem.variants'])
            ->orderBy('group_name')
            ->orderBy('created_at', 'desc')
            ->get();

        return $deals->map(fn (MenuDeal $deal) => $this->formatDeal($deal))->all();
    }

    /**
     * Create a new deal with bundled items.
     */
    public function createDeal(string $businessId, array $data): array
    {
        return DB::transaction(function () use ($businessId, $data) {
            $deal = MenuDeal::create([
                'business_id' => $businessId,
                'group_name' => trim((string) ($data['group_name'] ?? 'Special Deals')),
                'name' => trim((string) $data['name']),
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'price' => (float) $data['price'],
                'original_price' => isset($data['original_price']) && (float) $data['original_price'] > 0
                    ? (float) $data['original_price']
                    : null,
                'is_available' => isset($data['is_available']) ? (bool) $data['is_available'] : true,
                'ai_aliases' => isset($data['ai_aliases']) && is_array($data['ai_aliases'])
                    ? array_values(array_filter($data['ai_aliases']))
                    : [],
            ]);

            if (!empty($data['items']) && is_array($data['items'])) {
                foreach ($data['items'] as $itemData) {
                    $menuItemId = $itemData['menu_item_id'] ?? null;
                    if (!$menuItemId) continue;

                    MenuDealItem::create([
                        'menu_deal_id' => $deal->id,
                        'menu_item_id' => $menuItemId,
                        'quantity' => max((int) ($itemData['quantity'] ?? 1), 1),
                        'special_instructions' => $itemData['special_instructions'] ?? null,
                    ]);
                }
            }

            return $this->formatDeal($deal->fresh(['items.menuItem.variants']));
        });
    }

    /**
     * Update an existing deal.
     */
    public function updateDeal(string $businessId, string $dealId, array $data): array
    {
        $deal = MenuDeal::where('business_id', $businessId)->findOrFail($dealId);

        return DB::transaction(function () use ($deal, $data) {
            $deal->update([
                'group_name' => isset($data['group_name']) ? trim((string) $data['group_name']) : $deal->group_name,
                'name' => isset($data['name']) ? trim((string) $data['name']) : $deal->name,
                'description' => array_key_exists('description', $data) ? trim((string) $data['description']) : $deal->description,
                'price' => isset($data['price']) ? (float) $data['price'] : $deal->price,
                'original_price' => array_key_exists('original_price', $data) && (float) $data['original_price'] > 0
                    ? (float) $data['original_price']
                    : null,
                'is_available' => isset($data['is_available']) ? (bool) $data['is_available'] : $deal->is_available,
                'ai_aliases' => isset($data['ai_aliases']) && is_array($data['ai_aliases'])
                    ? array_values(array_filter($data['ai_aliases']))
                    : $deal->ai_aliases,
            ]);

            if (array_key_exists('items', $data) && is_array($data['items'])) {
                $deal->items()->delete();
                foreach ($data['items'] as $itemData) {
                    $menuItemId = $itemData['menu_item_id'] ?? null;
                    if (!$menuItemId) continue;

                    MenuDealItem::create([
                        'menu_deal_id' => $deal->id,
                        'menu_item_id' => $menuItemId,
                        'quantity' => max((int) ($itemData['quantity'] ?? 1), 1),
                        'special_instructions' => $itemData['special_instructions'] ?? null,
                    ]);
                }
            }

            return $this->formatDeal($deal->fresh(['items.menuItem.variants']));
        });
    }

    /**
     * Delete a deal.
     */
    public function deleteDeal(string $businessId, string $dealId): bool
    {
        $deal = MenuDeal::where('business_id', $businessId)->findOrFail($dealId);
        return (bool) $deal->delete();
    }

    /**
     * Bulk delete deals.
     */
    public function bulkDeleteDeals(string $businessId, array $dealIds): int
    {
        return MenuDeal::where('business_id', $businessId)
            ->whereIn('id', $dealIds)
            ->delete();
    }

    /**
     * Toggle availability.
     */
    public function toggleAvailability(string $businessId, string $dealId): array
    {
        $deal = MenuDeal::where('business_id', $businessId)->findOrFail($dealId);
        $deal->update(['is_available' => !$deal->is_available]);
        return $this->formatDeal($deal->fresh(['items.menuItem.variants']));
    }

    /**
     * Rename a deal group across all deals in the business.
     */
    public function renameGroup(string $businessId, string $oldGroup, string $newGroup): int
    {
        return MenuDeal::where('business_id', $businessId)
            ->where('group_name', $oldGroup)
            ->update(['group_name' => trim($newGroup)]);
    }

    /**
     * Delete a deal group across all deals in the business (reassigns to 'Special Deals' or deletes).
     */
    public function deleteGroup(string $businessId, string $groupName, bool $deleteDeals = false): int
    {
        if ($deleteDeals) {
            return MenuDeal::where('business_id', $businessId)
                ->where('group_name', $groupName)
                ->delete();
        }

        return MenuDeal::where('business_id', $businessId)
            ->where('group_name', $groupName)
            ->update(['group_name' => 'Special Deals']);
    }

    /**
     * Clean array formatter for deals.
     */
    public function formatDeal(MenuDeal $deal): array
    {
        $items = $deal->items->map(function (MenuDealItem $item) {
            $baseName = (string) ($item->menuItem?->name ?? 'Menu Item');
            $variantName = $item->special_instructions ? trim($item->special_instructions) : null;
            $displayName = $variantName && !str_contains($baseName, "({$variantName})")
                ? "{$baseName} ({$variantName})"
                : $baseName;

            $price = (float) ($item->menuItem?->price ?? 0);
            if ($variantName && $item->menuItem) {
                $rawVariants = $item->menuItem->variants ?? collect();
                $matchedVariant = $rawVariants->first(fn($v) =>
                    mb_strtolower($v->name) === mb_strtolower($variantName)
                    || (string)$v->id === (string)$variantName
                );
                if ($matchedVariant) {
                    $price = (float) ($matchedVariant->price_override ?? $matchedVariant->price ?? $price);
                }
            }

            return [
                'id' => (string) $item->id,
                'menu_item_id' => (string) $item->menu_item_id,
                'name' => $displayName,
                'quantity' => (int) $item->quantity,
                'price' => $price,
                'special_instructions' => $item->special_instructions,
            ];
        })->values()->all();

        // Calculate auto-suggested original value if omitted
        $calcOriginal = (float) array_reduce($items, fn ($sum, $i) => $sum + ($i['price'] * $i['quantity']), 0);
        $originalPrice = $deal->original_price ?: ($calcOriginal > $deal->price ? $calcOriginal : null);
        $savings = $originalPrice ? max(0, round($originalPrice - $deal->price, 2)) : 0;

        return [
            'id' => (string) $deal->id,
            'business_id' => (string) $deal->business_id,
            'group_name' => (string) ($deal->group_name ?: 'Special Deals'),
            'name' => (string) $deal->name,
            'description' => (string) ($deal->description ?? ''),
            'price' => (float) $deal->price,
            'original_price' => $originalPrice ? (float) $originalPrice : null,
            'savings' => (float) $savings,
            'is_available' => (bool) $deal->is_available,
            'ai_aliases' => $deal->ai_aliases ?? [],
            'items_count' => count($items),
            'items' => $items,
            'created_at' => $deal->created_at?->toIso8601String(),
        ];
    }
}
