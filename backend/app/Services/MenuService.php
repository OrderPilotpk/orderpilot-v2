<?php

namespace App\Services;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Collection;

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
        return MenuItem::with(['variants', 'addOns'])->findOrFail($id);
    }

    public function createMenuItem(array $data): MenuItem
    {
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
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'],
            'image_url' => $data['image_url'] ?? null,
            'is_available' => $data['is_available'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        if (!empty($data['variants'])) {
            foreach ($data['variants'] as $v) {
                $item->variants()->create([
                    'name' => $v['name'],
                    'price_override' => $v['price_override'] ?? null,
                    'sort_order' => $v['sort_order'] ?? 0,
                ]);
            }
        }

        if (!empty($data['add_ons'])) {
            foreach ($data['add_ons'] as $a) {
                $item->addOns()->create([
                    'name' => $a['name'],
                    'price' => $a['price'] ?? 0,
                    'is_available' => $a['is_available'] ?? true,
                ]);
            }
        }

        return $item->load(['variants', 'addOns']);
    }

    public function updateMenuItem(MenuItem $item, array $data): MenuItem
    {
        $item->update(array_filter([
            'category_id' => $data['category_id'] ?? null,
            'name' => $data['name'] ?? null,
            'description' => $data['description'] ?? null,
            'price' => $data['price'] ?? null,
            'image_url' => $data['image_url'] ?? null,
            'is_available' => $data['is_available'] ?? null,
            'sort_order' => $data['sort_order'] ?? null,
        ], fn ($val) => $val !== null));

        return $item->fresh(['variants', 'addOns']);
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
}
