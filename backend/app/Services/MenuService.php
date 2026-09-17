<?php

namespace App\Services;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class MenuService
{
    public function getCategories(): Collection
    {
        return MenuCategory::with(['items.variants', 'items.addOns'])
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
            ?? \App\Domain\MultiTenancy\CurrentBusinessResolver::id()
            ?? auth()->user()?->businesses()->first()?->id
            ?? auth()->user()?->business_id
            ?? \App\Models\Business::first()?->id;

        $name = trim($data['name']);
        $exists = MenuCategory::where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->exists();

        if ($exists) {
            throw \Illuminate\Validation\ValidationException::withMessages([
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
                throw \Illuminate\Validation\ValidationException::withMessages([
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
        return (bool) $category->delete();
    }

    public function getItems(): Collection
    {
        return MenuItem::with(['category', 'variants', 'addOns'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function getMenuItem(string $id): MenuItem
    {
        return MenuItem::with(['variants', 'addOns', 'category'])->findOrFail($id);
    }

    public function createMenuItem(array $data): MenuItem
    {
        return DB::transaction(function () use ($data) {
            $category = MenuCategory::find($data['category_id']);
            $businessId = $category?->business_id
                ?? $data['business_id']
                ?? \App\Domain\MultiTenancy\CurrentBusinessResolver::id()
                ?? auth()->user()?->businesses()->first()?->id
                ?? auth()->user()?->business_id
                ?? \App\Models\Business::first()?->id;

            $item = MenuItem::create([
                'business_id' => $businessId,
                'category_id' => $data['category_id'],
                'name' => trim($data['name']),
                'description' => isset($data['description']) ? trim((string)$data['description']) : null,
                'price' => $data['price'],
                'image_url' => isset($data['image_url']) && trim((string)$data['image_url']) !== '' ? trim((string)$data['image_url']) : null,
                'is_available' => $data['is_available'] ?? true,
                'sort_order' => $data['sort_order'] ?? 0,
                'aliases' => !empty($data['aliases']) ? array_values(array_filter(array_map('trim', (array)$data['aliases']))) : null,
                'ingredients' => !empty($data['ingredients']) ? array_values(array_filter(array_map('trim', (array)$data['ingredients']))) : null,
                'spice_level' => !empty($data['spice_level']) ? trim((string)$data['spice_level']) : null,
                'dietary_type' => !empty($data['dietary_type']) ? trim((string)$data['dietary_type']) : null,
                'serving_size' => !empty($data['serving_size']) ? trim((string)$data['serving_size']) : null,
                'prep_time_minutes' => isset($data['prep_time_minutes']) && $data['prep_time_minutes'] !== '' && $data['prep_time_minutes'] !== null ? (int)$data['prep_time_minutes'] : null,
            ]);

            if (!empty($data['variants'])) {
                foreach ($data['variants'] as $index => $v) {
                    if (empty($v['name']) || trim($v['name']) === '') continue;
                    $item->variants()->create([
                        'business_id' => $businessId,
                        'name' => trim($v['name']),
                        'price_override' => isset($v['price_override']) && $v['price_override'] !== '' ? $v['price_override'] : null,
                        'sort_order' => $v['sort_order'] ?? $index,
                    ]);
                }
            }

            if (!empty($data['add_ons'])) {
                foreach ($data['add_ons'] as $a) {
                    if (empty($a['name']) || trim($a['name']) === '') continue;
                    $item->addOns()->create([
                        'business_id' => $businessId,
                        'name' => trim($a['name']),
                        'price' => isset($a['price']) && $a['price'] !== '' ? $a['price'] : 0,
                        'is_available' => $a['is_available'] ?? true,
                    ]);
                }
            }

            return $item->fresh(['variants', 'addOns', 'category']);
        });
    }

    public function updateMenuItem(MenuItem $item, array $data): MenuItem
    {
        return DB::transaction(function () use ($item, $data) {
            $fieldsToUpdate = [];
            $allowedFields = [
                'category_id', 'name', 'description', 'price', 'image_url', 'is_available', 'sort_order',
                'aliases', 'ingredients', 'spice_level', 'dietary_type', 'serving_size', 'prep_time_minutes',
            ];
            foreach ($allowedFields as $field) {
                if (array_key_exists($field, $data)) {
                    $val = $data[$field];
                    if ($field === 'image_url') {
                        $fieldsToUpdate[$field] = !empty($val) && trim((string)$val) !== '' ? trim((string)$val) : null;
                    } elseif ($field === 'description') {
                        $fieldsToUpdate[$field] = $val !== null ? trim((string)$val) : null;
                    } elseif ($field === 'name') {
                        $fieldsToUpdate[$field] = trim((string)$val);
                    } elseif ($field === 'aliases' || $field === 'ingredients') {
                        $fieldsToUpdate[$field] = is_array($val) && !empty($val) ? array_values(array_filter(array_map('trim', $val))) : null;
                    } elseif ($field === 'spice_level' || $field === 'dietary_type' || $field === 'serving_size') {
                        $fieldsToUpdate[$field] = !empty($val) && trim((string)$val) !== '' ? trim((string)$val) : null;
                    } elseif ($field === 'prep_time_minutes') {
                        $fieldsToUpdate[$field] = $val !== null && $val !== '' ? (int)$val : null;
                    } else {
                        $fieldsToUpdate[$field] = $val;
                    }
                }
            }

            if (!empty($fieldsToUpdate)) {
                $item->update($fieldsToUpdate);
            }

            // Authoritative relational sync for variants
            if (array_key_exists('variants', $data)) {
                $incomingVariants = $data['variants'] ?? [];
                $existingVariants = $item->variants()->get()->keyBy('id');
                $keptVariantIds = [];

                foreach ($incomingVariants as $index => $v) {
                    if (empty($v['name']) || trim($v['name']) === '') continue;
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
                    if (empty($a['name']) || trim($a['name']) === '') continue;
                    $aId = $a['id'] ?? null;
                    if ($aId && $existingAddOns->has($aId)) {
                        $addOn = $existingAddOns->get($aId);
                        $addOn->update([
                            'name' => trim($a['name']),
                            'price' => isset($a['price']) && $a['price'] !== '' ? $a['price'] : 0,
                            'is_available' => $a['is_available'] ?? true,
                        ]);
                        $keptAddOnIds[] = $aId;
                    } else {
                        $newAddOn = $item->addOns()->create([
                            'business_id' => $item->business_id,
                            'name' => trim($a['name']),
                            'price' => isset($a['price']) && $a['price'] !== '' ? $a['price'] : 0,
                            'is_available' => $a['is_available'] ?? true,
                        ]);
                        $keptAddOnIds[] = $newAddOn->id;
                    }
                }

                // Delete add-ons removed by user
                $item->addOns()->whereNotIn('id', $keptAddOnIds)->delete();
            }

            return $item->fresh(['variants', 'addOns', 'category']);
        });
    }

    public function deleteMenuItem(MenuItem $item): bool
    {
        return (bool) $item->delete();
    }

    public function bulkDeleteCategories(array $ids): int
    {
        return MenuCategory::whereIn('id', $ids)->delete();
    }

    public function bulkDeleteMenuItems(array $ids): int
    {
        return MenuItem::whereIn('id', $ids)->delete();
    }

    public function deleteAddOnByName(string $name): int
    {
        $businessId = \App\Domain\MultiTenancy\CurrentBusinessResolver::id()
            ?? auth()->user()?->businesses()->first()?->id
            ?? auth()->user()?->business_id
            ?? \App\Models\Business::first()?->id;

        $cleanName = trim($name);
        $lowerName = strtolower($cleanName);

        return \App\Models\MenuItemAddOn::where('business_id', $businessId)
            ->where(function ($query) use ($lowerName) {
                $query->whereRaw('LOWER(name) = ?', [$lowerName])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$lowerName . ' - %'])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$lowerName . ' %']);
            })
            ->delete();
    }
}
