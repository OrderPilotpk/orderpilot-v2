<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuDeal;
use App\Models\MenuDealGroup;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MenuDealService
{
    /**
     * Get all deals for a business grouped with bundled items.
     */
    public function getDeals(string $businessId): array
    {
        $deals = MenuDeal::where('business_id', $businessId)
            ->with(['items.menuItem.variants', 'items.variant'])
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

            if (! empty($data['items']) && is_array($data['items'])) {
                foreach ($data['items'] as $itemData) {
                    $menuItemId = $itemData['menu_item_id'] ?? null;
                    if (! $menuItemId) {
                        continue;
                    }

                    $menuItem = MenuItem::where('business_id', $businessId)->with('variants')->find($menuItemId);
                    if (! $menuItem) {
                        throw ValidationException::withMessages([
                            'items' => ['The selected menu item does not belong to this business.'],
                        ]);
                    }

                    if (! $menuItem->is_available) {
                        throw ValidationException::withMessages([
                            'items' => ["The menu item '{$menuItem->name}' is sold out / unavailable and cannot be added to a deal."],
                        ]);
                    }

                    $variantId = $itemData['variant_id'] ?? null;
                    if (! $variantId && ! empty($itemData['special_instructions'])) {
                        $matchedVariant = $menuItem->variants->first(fn ($v) => (string) $v->id === (string) $itemData['special_instructions'] ||
                            mb_strtolower($v->name) === mb_strtolower($itemData['special_instructions'])
                        );
                        if ($matchedVariant) {
                            $variantId = (string) $matchedVariant->id;
                        }
                    }

                    MenuDealItem::create([
                        'menu_deal_id' => $deal->id,
                        'menu_item_id' => $menuItem->id,
                        'variant_id' => $variantId,
                        'quantity' => max((int) ($itemData['quantity'] ?? 1), 1),
                        'special_instructions' => $itemData['special_instructions'] ?? null,
                    ]);
                }
            }

            return $this->formatDeal($deal->fresh(['items.menuItem.variants', 'items.variant']));
        });
    }

    /**
     * Update an existing deal.
     */
    public function updateDeal(string $businessId, string $dealId, array $data): array
    {
        $deal = MenuDeal::where('business_id', $businessId)->findOrFail($dealId);

        return DB::transaction(function () use ($deal, $businessId, $data) {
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
                    if (! $menuItemId) {
                        continue;
                    }

                    $menuItem = MenuItem::where('business_id', $businessId)->with('variants')->find($menuItemId);
                    if (! $menuItem) {
                        throw ValidationException::withMessages([
                            'items' => ['The selected menu item does not belong to this business.'],
                        ]);
                    }

                    if (! $menuItem->is_available) {
                        throw ValidationException::withMessages([
                            'items' => ["The menu item '{$menuItem->name}' is sold out / unavailable and cannot be added to a deal."],
                        ]);
                    }

                    $variantId = $itemData['variant_id'] ?? null;
                    if (! $variantId && ! empty($itemData['special_instructions'])) {
                        $matchedVariant = $menuItem->variants->first(fn ($v) => (string) $v->id === (string) $itemData['special_instructions'] ||
                            mb_strtolower($v->name) === mb_strtolower($itemData['special_instructions'])
                        );
                        if ($matchedVariant) {
                            $variantId = (string) $matchedVariant->id;
                        }
                    }

                    MenuDealItem::create([
                        'menu_deal_id' => $deal->id,
                        'menu_item_id' => $menuItem->id,
                        'variant_id' => $variantId,
                        'quantity' => max((int) ($itemData['quantity'] ?? 1), 1),
                        'special_instructions' => $itemData['special_instructions'] ?? null,
                    ]);
                }
            }

            return $this->formatDeal($deal->fresh(['items.menuItem.variants', 'items.variant']));
        });
    }

    /**
     * Delete a deal.
     */
    public function deleteDeal(string $businessId, string $dealId): bool
    {
        $deal = MenuDeal::where('business_id', $businessId)->findOrFail($dealId);

        $deleted = (bool) $deal->delete();
        if ($deleted) {
            app(MenuDealImageService::class)->forget([$deal]);
        }

        return $deleted;
    }

    /**
     * Bulk delete deals.
     */
    public function bulkDeleteDeals(string $businessId, array $dealIds): int
    {
        $withPictures = MenuDeal::where('business_id', $businessId)
            ->whereIn('id', $dealIds)
            ->whereNotNull('image_path')
            ->get(['id', 'image_disk', 'image_path']);
        $deleted = MenuDeal::where('business_id', $businessId)
            ->whereIn('id', $dealIds)
            ->delete();
        app(MenuDealImageService::class)->forget($withPictures);

        return $deleted;
    }

    /**
     * Toggle availability.
     */
    public function toggleAvailability(string $businessId, string $dealId): array
    {
        $deal = MenuDeal::where('business_id', $businessId)->findOrFail($dealId);
        $deal->update(['is_available' => ! $deal->is_available]);

        return $this->formatDeal($deal->fresh(['items.menuItem.variants', 'items.variant']));
    }

    /**
     * Get all deal groups for a business (persisted + derived from existing deals + default).
     */
    public function getDealGroups(string $businessId): array
    {
        $persisted = MenuDealGroup::where('business_id', $businessId)->orderBy('name')->pluck('name')->all();
        $fromDeals = MenuDeal::where('business_id', $businessId)
            ->whereNotNull('group_name')
            ->distinct()
            ->pluck('group_name')
            ->all();

        $all = array_merge(['Special Deals'], $persisted, $fromDeals);
        $unique = [];
        $seen = [];
        foreach ($all as $group) {
            $trimmed = trim((string) $group);
            if ($trimmed === '') {
                continue;
            }
            $lower = mb_strtolower($trimmed);
            if (! isset($seen[$lower])) {
                $seen[$lower] = true;
                $unique[] = $trimmed;
            }
        }

        return $unique;
    }

    /**
     * Persist a new deal group independently.
     */
    public function createDealGroup(string $businessId, string $name): string
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'name' => ['Group name cannot be blank.'],
            ]);
        }

        $lower = mb_strtolower($trimmed);
        $exists = MenuDealGroup::where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [$lower])
            ->exists()
            || MenuDeal::where('business_id', $businessId)
            ->whereRaw('LOWER(group_name) = ?', [$lower])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => ['A deal group with this name already exists in this restaurant.'],
            ]);
        }

        MenuDealGroup::create([
            'business_id' => $businessId,
            'name' => $trimmed,
        ]);

        return $trimmed;
    }

    /**
     * Rename a deal group across persisted groups and all deals in the business.
     */
    public function renameGroup(string $businessId, string $oldGroup, string $newGroup): int
    {
        $trimmedOld = trim($oldGroup);
        $trimmedNew = trim($newGroup);

        if ($trimmedNew === '') {
            throw ValidationException::withMessages([
                'new_group' => ['New group name cannot be blank.'],
            ]);
        }

        if (mb_strtolower($trimmedOld) === mb_strtolower($trimmedNew)) {
            return 0;
        }

        $lowerNew = mb_strtolower($trimmedNew);
        $duplicateExists = MenuDealGroup::where('business_id', $businessId)
            ->where('name', '!=', $trimmedOld)
            ->whereRaw('LOWER(name) = ?', [$lowerNew])
            ->exists()
            || MenuDeal::where('business_id', $businessId)
            ->where('group_name', '!=', $trimmedOld)
            ->whereRaw('LOWER(group_name) = ?', [$lowerNew])
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'new_group' => ['A deal group with this name already exists in this restaurant.'],
            ]);
        }

        return DB::transaction(function () use ($businessId, $trimmedOld, $trimmedNew) {
            $groupRow = MenuDealGroup::where('business_id', $businessId)
                ->where('name', $trimmedOld)
                ->first();

            if ($groupRow) {
                $groupRow->update(['name' => $trimmedNew]);
            } else {
                MenuDealGroup::firstOrCreate([
                    'business_id' => $businessId,
                    'name' => $trimmedNew,
                ]);
            }

            return MenuDeal::where('business_id', $businessId)
                ->where('group_name', $trimmedOld)
                ->update(['group_name' => $trimmedNew]);
        });
    }

    /**
     * Delete a deal group across persisted groups and deals in the business (reassigns to 'Special Deals' or deletes).
     */
    public function deleteGroup(string $businessId, string $groupName, bool $deleteDeals = false): int
    {
        $trimmed = trim($groupName);

        if (mb_strtolower($trimmed) === mb_strtolower('Special Deals')) {
            throw ValidationException::withMessages([
                'group_name' => ['The default group "Special Deals" cannot be deleted.'],
            ]);
        }

        return DB::transaction(function () use ($businessId, $trimmed, $deleteDeals) {
            MenuDealGroup::where('business_id', $businessId)
                ->where('name', $trimmed)
                ->delete();

            if ($deleteDeals) {
                $withPictures = MenuDeal::where('business_id', $businessId)
                    ->where('group_name', $trimmed)
                    ->whereNotNull('image_path')
                    ->get(['id', 'image_disk', 'image_path']);
                $deleted = MenuDeal::where('business_id', $businessId)
                    ->where('group_name', $trimmed)
                    ->delete();
                app(MenuDealImageService::class)->forget($withPictures);

                return $deleted;
            }

            return MenuDeal::where('business_id', $businessId)
                ->where('group_name', $trimmed)
                ->update(['group_name' => 'Special Deals']);
        });
    }

    /**
     * Clean array formatter for deals.
     */
    public function formatDeal(MenuDeal $deal): array
    {
        $items = $deal->items->map(function (MenuDealItem $item) {
            $baseName = (string) ($item->menuItem?->name ?? 'Menu Item');

            // Prefer stable variant relation if present
            $variant = $item->variant;
            if (! $variant && $item->variant_id && $item->menuItem) {
                $variant = $item->menuItem->variants?->firstWhere('id', $item->variant_id);
            }
            if (! $variant && $item->special_instructions && $item->menuItem) {
                $rawVariants = $item->menuItem->variants ?? collect();
                $variant = $rawVariants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($item->special_instructions)
                    || (string) $v->id === (string) $item->special_instructions
                );
            }

            $variantName = $variant ? $variant->name : ($item->special_instructions ? trim($item->special_instructions) : null);
            $displayName = $variantName && ! str_contains($baseName, "({$variantName})")
                ? "{$baseName} ({$variantName})"
                : $baseName;

            $price = (float) ($item->menuItem?->price ?? 0);
            if ($variant) {
                $price = (float) ($variant->price_override ?? $variant->price ?? $price);
            }

            return [
                'id' => (string) $item->id,
                'menu_item_id' => (string) $item->menu_item_id,
                'variant_id' => $item->variant_id ?: ($variant ? (string) $variant->id : null),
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
            'image_url' => $deal->image_url,
            'ai_aliases' => $deal->ai_aliases ?? [],
            'items_count' => count($items),
            'items' => $items,
            'created_at' => $deal->created_at?->toIso8601String(),
        ];
    }
}
