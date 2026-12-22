<?php

namespace App\Services;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\MenuCache;
use App\Domain\Restaurant\Services\MenuItemImageService;
use App\Models\MenuCategory;
use App\Models\MenuDealItem;
use App\Models\MenuImportLog;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MenuService
{
    public function getCategories(): Collection
    {
        return MenuCategory::with(['items.variants', 'items.addOns.addonItem'])
            ->orderBy('sort_order')
            ->get();
    }

    public function getCategoryList(): Collection
    {
        return MenuCategory::withCount('items')->orderBy('sort_order')->get();
    }

    public function createCategory(array $data): MenuCategory
    {
        $businessId = $data['business_id']
            ?? CurrentBusinessResolver::id()
            ?? auth()->user()?->business_id
            ?? throw new \RuntimeException('Business context required.');

        $name = trim($data['name']);
        $exists = MenuCategory::where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => ['A category with this name already exists.'],
            ]);
        }

        return MenuCategory::create([
            'business_id' => $businessId,
            'name' => $name,
            'description' => $data['description'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    public function updateCategory(MenuCategory $category, array $data): MenuCategory
    {
        if (isset($data['name']) && trim($data['name']) !== '') {
            $name = trim($data['name']);
            $exists = MenuCategory::where('business_id', $category->business_id)
                ->where('id', '!=', $category->id)
                ->whereRaw('LOWER(name) = ?', [strtolower($name)])
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'name' => ['A category with this name already exists.'],
                ]);
            }
            $data['name'] = $name;
        }

        $category->update(array_filter([
            'name' => $data['name'] ?? null,
            'description' => $data['description'] ?? null,
            'sort_order' => $data['sort_order'] ?? null,
            'is_active' => $data['is_active'] ?? null,
        ], fn ($val) => $val !== null));

        return $category->fresh();
    }

    public function deleteCategory(MenuCategory $category): bool
    {
        if ($category->items()->exists()) {
            throw ValidationException::withMessages([
                'category' => ['Cannot delete category that contains items. Please reassign or delete items first.'],
            ]);
        }

        return (bool) $category->delete();
    }

    public function getItems(): Collection
    {
        return MenuItem::with(['category', 'variants', 'addOns.addonItem'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function getMenuItem(string $id): MenuItem
    {
        return MenuItem::with(['variants', 'addOns.addonItem', 'category'])->findOrFail($id);
    }

    public function createMenuItem(array $data): MenuItem
    {
        return DB::transaction(function () use ($data) {
            $businessId = $data['business_id']
                ?? CurrentBusinessResolver::id()
                ?? auth()->user()?->business_id
                ?? throw new \RuntimeException('Business context required.');

            // Tenant isolation: verify category belongs to current business
            $category = MenuCategory::where('business_id', $businessId)->find($data['category_id']);
            if (! $category) {
                throw ValidationException::withMessages([
                    'category_id' => ['The selected category does not belong to this business.'],
                ]);
            }

            $item = MenuItem::create([
                'business_id' => $businessId,
                'category_id' => $category->id,
                'name' => trim($data['name']),
                'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
                'price' => $data['price'],
                'is_available' => $data['is_available'] ?? true,
                'is_addon' => (bool) ($data['is_addon'] ?? $data['isAddon'] ?? false),
                'sort_order' => $data['sort_order'] ?? 0,
                'aliases' => ! empty($data['aliases']) ? array_values(array_filter(array_map('trim', (array) $data['aliases']))) : null,
                'ingredients' => ! empty($data['ingredients']) ? array_values(array_filter(array_map('trim', (array) $data['ingredients']))) : null,
                'spice_level' => ! empty($data['spice_level']) ? trim((string) $data['spice_level']) : null,
                'dietary_type' => ! empty($data['dietary_type']) ? trim((string) $data['dietary_type']) : null,
                'serving_size' => ! empty($data['serving_size']) ? trim((string) $data['serving_size']) : null,
                'prep_time_minutes' => isset($data['prep_time_minutes']) && $data['prep_time_minutes'] !== '' && $data['prep_time_minutes'] !== null ? (int) $data['prep_time_minutes'] : null,
            ]);

            if (! empty($data['variants'])) {
                foreach ($data['variants'] as $index => $v) {
                    if (empty($v['name']) || trim($v['name']) === '') {
                        continue;
                    }
                    $item->variants()->create([
                        'business_id' => $businessId,
                        'name' => trim($v['name']),
                        'price_override' => isset($v['price_override']) && $v['price_override'] !== '' ? $v['price_override'] : ($v['price'] ?? null),
                        'sort_order' => $v['sort_order'] ?? $index,
                    ]);
                }
            }

            if (! empty($data['add_ons'])) {
                foreach ($data['add_ons'] as $a) {
                    $addonItemId = $a['addon_item_id'] ?? $a['addonItemId'] ?? null;
                    $aName = trim((string) ($a['name'] ?? ''));
                    $aPrice = isset($a['price']) && $a['price'] !== '' ? (float) $a['price'] : 0.00;

                    if ($addonItemId) {
                        $addonMenuItem = MenuItem::where('business_id', $businessId)->find($addonItemId);
                        if (! $addonMenuItem) {
                            throw ValidationException::withMessages([
                                'add_ons' => ['The selected add-on item does not belong to this business.'],
                            ]);
                        }
                        if ($addonMenuItem->id === $item->id) {
                            throw ValidationException::withMessages([
                                'add_ons' => ['A menu item cannot attach itself as an add-on.'],
                            ]);
                        }
                        $aName = $addonMenuItem->name;
                        $aPrice = (float) $addonMenuItem->price;
                    } elseif (! empty($a['id']) && ! str_starts_with((string) $a['id'], 'add_') && ! str_starts_with((string) $a['id'], 'var_')) {
                        $addonMenuItem = MenuItem::where('business_id', $businessId)->find($a['id']);
                        if ($addonMenuItem && $addonMenuItem->id !== $item->id) {
                            $addonItemId = $addonMenuItem->id;
                            $aName = $addonMenuItem->name;
                            $aPrice = (float) $addonMenuItem->price;
                        }
                    }

                    if (empty($aName)) {
                        continue;
                    }

                    $item->addOns()->create([
                        'business_id' => $businessId,
                        'addon_item_id' => $addonItemId,
                        'name' => $aName,
                        'price' => $aPrice,
                        'is_available' => $a['is_available'] ?? true,
                    ]);
                }
            }

            return $item->fresh(['variants', 'addOns.addonItem', 'category']);
        });
    }

    public function updateMenuItem(MenuItem $item, array $data): MenuItem
    {
        // Concurrent edit / lost update conflict detection
        $incomingTimestamp = $data['updated_at'] ?? $data['last_updated_at'] ?? null;
        if ($incomingTimestamp && $item->updated_at) {
            $parsedIncoming = Carbon::parse($incomingTimestamp)->timestamp;
            $serverTimestamp = $item->updated_at->timestamp;
            if (abs($serverTimestamp - $parsedIncoming) > 1 && $serverTimestamp > $parsedIncoming) {
                throw ValidationException::withMessages([
                    'updated_at' => ['STALE_UPDATE_CONFLICT: This menu item was modified by another user. Please refresh and review before saving.'],
                ]);
            }
        }

        // Tenant isolation: verify category belongs to same business
        if (array_key_exists('category_id', $data) && $data['category_id'] !== $item->category_id) {
            $categoryExists = MenuCategory::where('business_id', $item->business_id)
                ->where('id', $data['category_id'])
                ->exists();
            if (! $categoryExists) {
                throw ValidationException::withMessages([
                    'category_id' => ['The selected category does not belong to this business.'],
                ]);
            }
        }

        return DB::transaction(function () use ($item, $data) {
            $fieldsToUpdate = [];
            $allowedFields = [
                'category_id', 'name', 'description', 'price', 'is_available', 'is_addon', 'sort_order',
                'aliases', 'ingredients', 'spice_level', 'dietary_type', 'serving_size', 'prep_time_minutes',
            ];
            foreach ($allowedFields as $field) {
                if (array_key_exists($field, $data)) {
                    $val = $data[$field];
                    if ($field === 'description') {
                        $fieldsToUpdate[$field] = $val !== null && trim((string) $val) !== '' ? trim((string) $val) : null;
                    } elseif ($field === 'name') {
                        $fieldsToUpdate[$field] = trim((string) $val);
                    } elseif ($field === 'aliases' || $field === 'ingredients') {
                        $fieldsToUpdate[$field] = is_array($val) && ! empty($val) ? array_values(array_filter(array_map('trim', $val))) : null;
                    } elseif ($field === 'spice_level' || $field === 'dietary_type' || $field === 'serving_size') {
                        $fieldsToUpdate[$field] = ! empty($val) && trim((string) $val) !== '' ? trim((string) $val) : null;
                    } elseif ($field === 'prep_time_minutes') {
                        $fieldsToUpdate[$field] = $val !== null && $val !== '' ? (int) $val : null;
                    } else {
                        $fieldsToUpdate[$field] = $val;
                    }
                }
            }

            if (! empty($fieldsToUpdate)) {
                $item->update($fieldsToUpdate);
            }

            // Authoritative relational sync for variants
            if (array_key_exists('variants', $data)) {
                $incomingVariants = $data['variants'] ?? [];
                $existingVariants = $item->variants()->get()->keyBy('id');
                $keptVariantIds = [];

                foreach ($incomingVariants as $index => $v) {
                    if (empty($v['name']) || trim($v['name']) === '') {
                        continue;
                    }
                    $vId = $v['id'] ?? null;
                    if ($vId && $existingVariants->has($vId)) {
                        $variant = $existingVariants->get($vId);
                        $variant->update([
                            'name' => trim($v['name']),
                            'price_override' => isset($v['price_override']) && $v['price_override'] !== '' ? $v['price_override'] : null,
                            'sort_order' => $v['sort_order'] ?? $index,
                        ]);
                        $keptVariantIds[] = $vId;
                    } else {
                        $newVariant = $item->variants()->create([
                            'business_id' => $item->business_id,
                            'name' => trim($v['name']),
                            'price_override' => isset($v['price_override']) && $v['price_override'] !== '' ? $v['price_override'] : null,
                            'sort_order' => $v['sort_order'] ?? $index,
                        ]);
                        $keptVariantIds[] = $newVariant->id;
                    }
                }

                // Delete variants removed by user
                $item->variants()->whereNotIn('id', $keptVariantIds)->delete();
            }

            // Authoritative relational sync for add-ons
            if (array_key_exists('add_ons', $data)) {
                $incomingAddOns = $data['add_ons'] ?? [];
                $existingAddOns = $item->addOns()->get()->keyBy('id');
                $keptAddOnIds = [];

                foreach ($incomingAddOns as $a) {
                    $addonItemId = $a['addon_item_id'] ?? $a['addonItemId'] ?? null;
                    $aName = trim((string) ($a['name'] ?? ''));
                    $aPrice = isset($a['price']) && $a['price'] !== '' ? (float) $a['price'] : 0.00;

                    // Handle explicit retirement of a specific legacy add-on replaced by this new relational add-on
                    $replacesLegacyId = $a['replaces_addon_id'] ?? $a['legacy_addon_id'] ?? null;
                    if ($replacesLegacyId && $existingAddOns->has($replacesLegacyId)) {
                        $legacyRow = $existingAddOns->get($replacesLegacyId);
                        if ($legacyRow && $legacyRow->addon_item_id === null) {
                            $legacyRow->delete();
                            $existingAddOns->forget($replacesLegacyId);
                        }
                    }

                    if ($addonItemId) {
                        $addonMenuItem = MenuItem::where('business_id', $item->business_id)->find($addonItemId);
                        if (! $addonMenuItem) {
                            throw ValidationException::withMessages([
                                'add_ons' => ['The selected add-on item does not belong to this business.'],
                            ]);
                        }
                        if ($addonMenuItem->id === $item->id) {
                            throw ValidationException::withMessages([
                                'add_ons' => ['A menu item cannot attach itself as an add-on.'],
                            ]);
                        }
                        $aName = $addonMenuItem->name;
                        $aPrice = (float) $addonMenuItem->price;
                    } elseif (! empty($a['id']) && ! str_starts_with((string) $a['id'], 'add_') && ! str_starts_with((string) $a['id'], 'var_') && ! $existingAddOns->has($a['id'])) {
                        $addonMenuItem = MenuItem::where('business_id', $item->business_id)->find($a['id']);
                        if ($addonMenuItem && $addonMenuItem->id !== $item->id) {
                            $addonItemId = $addonMenuItem->id;
                            $aName = $addonMenuItem->name;
                            $aPrice = (float) $addonMenuItem->price;
                        }
                    }

                    if (empty($aName)) {
                        continue;
                    }

                    $aId = $a['id'] ?? null;
                    if ($aId && $existingAddOns->has($aId)) {
                        $addOn = $existingAddOns->get($aId);
                        $addOn->update([
                            'addon_item_id' => $addonItemId ?: $addOn->addon_item_id,
                            'name' => $aName,
                            'price' => $aPrice,
                            'is_available' => $a['is_available'] ?? true,
                        ]);
                        $keptAddOnIds[] = $aId;
                    } else {
                        $newAddOn = $item->addOns()->create([
                            'business_id' => $item->business_id,
                            'addon_item_id' => $addonItemId,
                            'name' => $aName,
                            'price' => $aPrice,
                            'is_available' => $a['is_available'] ?? true,
                        ]);
                        $keptAddOnIds[] = $newAddOn->id;
                    }
                }

                // Delete only relational add-ons that were removed by user (preserve unlinked legacy add-ons with addon_item_id = null)
                $item->addOns()->whereNotNull('addon_item_id')->whereNotIn('id', $keptAddOnIds)->delete();

                // If explicit retired legacy add-on IDs are specified, delete only those exact IDs
                if (! empty($data['retired_legacy_addon_ids']) && is_array($data['retired_legacy_addon_ids'])) {
                    $item->addOns()->whereNull('addon_item_id')->whereIn('id', $data['retired_legacy_addon_ids'])->delete();
                }
            }

            // If this menu item is attached as an add-on to other items, sync its name and price
            MenuItemAddOn::where('addon_item_id', $item->id)->update([
                'name' => $item->name,
                'price' => (float) $item->price,
                'is_available' => (bool) $item->is_available,
            ]);

            // The deletes above work on the query builder and do not fire model events.
            MenuCache::bump($item->business_id);

            return $item->fresh(['variants', 'addOns.addonItem', 'category']);
        });
    }

    public function deleteMenuItem(MenuItem $item): bool
    {
        // Prevent deleting items that belong to active deals
        $hasActiveDeals = MenuDealItem::where('menu_item_id', $item->id)
            ->whereHas('deal', fn ($q) => $q->where('is_available', true))
            ->exists();

        if ($hasActiveDeals) {
            throw ValidationException::withMessages([
                'item' => ['Cannot delete menu item that is part of an active deal. Please update or deactivate the deal first.'],
            ]);
        }

        $deleted = (bool) $item->delete();
        if ($deleted) {
            app(MenuItemImageService::class)->forget([$item]);
        }

        return $deleted;
    }

    public function bulkDeleteCategories(array $ids): int
    {
        $hasItems = MenuItem::whereIn('category_id', $ids)->exists();
        if ($hasItems) {
            throw ValidationException::withMessages([
                'category' => ['Cannot delete categories that contain items. Please reassign or delete items first.'],
            ]);
        }

        $businessIds = MenuCategory::whereIn('id', $ids)->pluck('business_id')->unique();
        $deleted = MenuCategory::whereIn('id', $ids)->delete();
        $businessIds->each(fn ($id) => MenuCache::bump($id));

        return $deleted;
    }

    public function bulkDeleteMenuItems(array $ids): int
    {
        $hasActiveDeals = MenuDealItem::whereIn('menu_item_id', $ids)
            ->whereHas('deal', fn ($q) => $q->where('is_available', true))
            ->exists();

        if ($hasActiveDeals) {
            throw ValidationException::withMessages([
                'items' => ['Cannot delete menu items that are part of active deals. Please update or deactivate the deals first.'],
            ]);
        }

        $businessIds = MenuItem::whereIn('id', $ids)->pluck('business_id')->unique();
        $withPictures = MenuItem::whereIn('id', $ids)->whereNotNull('image_path')->get(['id', 'image_disk', 'image_path']);
        $deleted = MenuItem::whereIn('id', $ids)->delete();
        app(MenuItemImageService::class)->forget($withPictures);
        $businessIds->each(fn ($id) => MenuCache::bump($id));

        return $deleted;
    }

    public function detachAddOn(string $addonId, ?string $parentItemId = null): int
    {
        $businessId = CurrentBusinessResolver::id()
            ?? auth()->user()?->business_id
            ?? throw new \RuntimeException('Business context required.');

        $query = MenuItemAddOn::where('business_id', $businessId);
        if ($parentItemId) {
            $query->where('item_id', $parentItemId);
        }

        $deleted = $query->where(function ($q) use ($addonId) {
            $q->where('id', $addonId)
                ->orWhere('addon_item_id', $addonId);
        })->delete();
        MenuCache::bump($businessId);

        return $deleted;
    }

    public function attachAddOn(string $addonItemId, array $parentItemIds): array
    {
        $businessId = CurrentBusinessResolver::id()
            ?? auth()->user()?->business_id
            ?? throw new \RuntimeException('Business context required.');

        $addonItem = MenuItem::where('business_id', $businessId)->find($addonItemId);
        if (! $addonItem) {
            throw ValidationException::withMessages([
                'addon_item_id' => ['The selected add-on item does not belong to this business.'],
            ]);
        }

        if (empty($parentItemIds)) {
            throw ValidationException::withMessages([
                'parent_item_ids' => ['At least one parent menu item must be selected.'],
            ]);
        }

        $parentItems = MenuItem::where('business_id', $businessId)
            ->whereIn('id', $parentItemIds)
            ->get()
            ->keyBy('id');

        foreach ($parentItemIds as $pid) {
            if ($pid === $addonItemId) {
                throw ValidationException::withMessages([
                    'parent_item_ids' => ['A menu item cannot attach itself as an add-on.'],
                ]);
            }

            if (! $parentItems->has($pid)) {
                throw ValidationException::withMessages([
                    'parent_item_ids' => ["Selected parent item {$pid} does not belong to this business."],
                ]);
            }
        }

        return DB::transaction(function () use ($businessId, $addonItem, $parentItemIds, $parentItems) {
            $attachedCount = 0;
            $skippedCount = 0;

            foreach ($parentItemIds as $pid) {
                $alreadyAttached = MenuItemAddOn::where('business_id', $businessId)
                    ->where('item_id', $pid)
                    ->where('addon_item_id', $addonItem->id)
                    ->exists();

                if ($alreadyAttached) {
                    $skippedCount++;
                    continue;
                }

                $parent = $parentItems->get($pid);
                $parent->addOns()->create([
                    'business_id' => $businessId,
                    'addon_item_id' => $addonItem->id,
                    'name' => $addonItem->name,
                    'price' => (float) $addonItem->price,
                    'is_available' => true,
                ]);
                $attachedCount++;
            }

            return [
                'addon_item_id' => $addonItem->id,
                'attached_count' => $attachedCount,
                'skipped_count' => $skippedCount,
                'total_parents' => count($parentItemIds),
            ];
        });
    }

    /**
     * Links add-ons named by "link" to the menu item of that name in this business (case-insensitive), at that item's own price. With no
     * such item, the add-on is kept only with the price the owner gave (and saw); without one it is dropped, never saved at 0.
     *
     * @param  list<array{0: MenuItem, 1: list<array<string, mixed>>}>  $deferred
     */
    private function linkAddOnsByName(string $businessId, array $deferred): void
    {
        $byName = [];
        foreach (MenuItem::where('business_id', $businessId)->orderBy('created_at')->get(['id', 'name', 'price']) as $menuItem) {
            $byName[mb_strtolower(trim((string) $menuItem->name))] ??= $menuItem;
        }

        foreach ($deferred as [$item, $links]) {
            $seen = [];
            foreach ($item->addOns()->get(['name']) as $existing) {
                $seen[mb_strtolower(trim((string) $existing->name))] = true;
            }
            foreach ($links as $a) {
                $name = trim((string) ($a['name'] ?? ''));
                $target = $byName[mb_strtolower($name)] ?? null;
                if ($target !== null && $target->id !== $item->id) {
                    $values = ['addon_item_id' => $target->id, 'name' => (string) $target->name, 'price' => (float) $target->price];
                } elseif ($name !== '' && isset($a['price']) && $a['price'] !== '' && $a['price'] !== null) {
                    $values = ['addon_item_id' => null, 'name' => $name, 'price' => (float) $a['price']];
                } else {
                    continue;
                }
                $key = mb_strtolower($values['name']);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $item->addOns()->create($values + ['business_id' => $businessId, 'is_available' => $a['is_available'] ?? true]);
            }
        }
    }

    public function bulkImportMenuItems(array $itemsData, ?string $idempotencyKey = null): array
    {
        $businessId = CurrentBusinessResolver::id()
            ?? auth()->user()?->business_id
            ?? throw new \RuntimeException('Business context required.');

        if ($idempotencyKey) {
            $existingLog = MenuImportLog::where('business_id', $businessId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingLog) {
                $loggedIds = $existingLog->created_item_ids ?? [];
                $stillThere = MenuItem::where('business_id', $businessId)
                    ->whereIn('id', $loggedIds)
                    ->with(['variants', 'addOns.addonItem', 'category'])
                    ->get();
                // A retry (double click, lost response) finds every item it created: return them, add nothing.
                if ($stillThere->count() === count($loggedIds)) {
                    return $stillThere->all();
                }
                // Some or all of those items were deleted since: this is a new import, not a retry. Without this, importing the
                // same photos again after deleting the items "added 0" and called them duplicates. Name de-duplication below
                // still keeps any item that remains from being doubled.
                $existingLog->delete();
            }
        }

        return DB::transaction(function () use ($itemsData, $businessId, $idempotencyKey) {
            // Prevent duplicate items: collect existing items for this business
            $existingItemNames = MenuItem::where('business_id', $businessId)
                ->pluck('name')
                ->map(fn($n) => mb_strtolower(trim($n)))
                ->flip()
                ->all();

            $createdItems = [];
            $deferredLinks = [];
            foreach ($itemsData as $itemData) {
                $cleanName = mb_strtolower(trim($itemData['name']));
                // Disallow duplicate item creation: skip if already exists in catalog or earlier in this import
                if (isset($existingItemNames[$cleanName])) {
                    continue;
                }
                $existingItemNames[$cleanName] = true;

                // An add-on with "link" names another item, possibly one created later in this same import: linked once all exist.
                $links = [];
                if (! empty($itemData['add_ons']) && is_array($itemData['add_ons'])) {
                    $isLink = fn ($a) => is_array($a) && ! empty($a['link']) && empty($a['addon_item_id']);
                    $links = array_values(array_filter($itemData['add_ons'], $isLink));
                    $itemData['add_ons'] = array_values(array_filter($itemData['add_ons'], fn ($a) => ! $isLink($a)));
                }

                $item = $this->createMenuItem($itemData);
                $createdItems[] = $item;
                if ($links !== []) {
                    $deferredLinks[] = [$item, $links];
                }
            }

            if ($deferredLinks !== []) {
                $this->linkAddOnsByName($businessId, $deferredLinks);
                $createdItems = array_map(fn (MenuItem $i) => $i->fresh(['variants', 'addOns.addonItem', 'category']), $createdItems);
            }

            if ($idempotencyKey && ! empty($createdItems)) {
                MenuImportLog::create([
                    'business_id' => $businessId,
                    'idempotency_key' => $idempotencyKey,
                    'created_item_ids' => collect($createdItems)->pluck('id')->all(),
                    'items_count' => count($createdItems),
                ]);
            }

            return $createdItems;
        });
    }
}
