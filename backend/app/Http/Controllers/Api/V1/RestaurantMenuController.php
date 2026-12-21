<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\MenuCategory;
use App\Services\MenuService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RestaurantMenuController extends Controller
{
    /** Plain wording for the price ceiling (Rs. 10,000,000) on every price field a menu item can carry. */
    private const PRICE_MESSAGES = [
        'price.max' => 'The price cannot be more than Rs. 10,000,000.',
        'variants.*.price_override.max' => 'A variant price cannot be more than Rs. 10,000,000.',
        'add_ons.*.price.max' => 'An add-on price cannot be more than Rs. 10,000,000.',
        'items.*.price.max' => 'A price cannot be more than Rs. 10,000,000.',
        'items.*.variants.*.price_override.max' => 'A variant price cannot be more than Rs. 10,000,000.',
        'items.*.variants.*.price.max' => 'A variant price cannot be more than Rs. 10,000,000.',
        'items.*.add_ons.*.price.max' => 'An add-on price cannot be more than Rs. 10,000,000.',
        'items.*.add_ons.*.price.required_without' => 'Each add-on needs a price.',
    ];

    public function __construct(
        private readonly MenuService $menuService
    ) {}

    public function index(): JsonResponse
    {
        $menu = $this->menuService->getCategories();

        return ApiResponse::success($menu);
    }

    public function categories(): JsonResponse
    {
        $categories = $this->menuService->getCategoryList();

        return ApiResponse::success($categories);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $businessId = CurrentBusinessResolver::id()
            ?? auth()->user()?->business_id
            ?? throw new \RuntimeException('Business context required.');

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('menu_categories', 'name')
                    ->where('business_id', $businessId),
            ],
            'description' => 'nullable|string',
            'sort_order' => 'nullable|integer',
        ], [
            'name.unique' => 'A category with this name already exists.',
        ]);

        $validated['business_id'] = $businessId;
        $category = $this->menuService->createCategory($validated);

        return ApiResponse::success($category, [], 201);
    }

    public function updateCategory(Request $request, string $id): JsonResponse
    {
        $category = MenuCategory::findOrFail($id);
        $businessId = $category->business_id;

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('menu_categories', 'name')
                    ->where('business_id', $businessId)
                    ->ignore($category->id),
            ],
            'description' => 'nullable|string',
            'sort_order' => 'sometimes|integer',
            'is_active' => 'sometimes|boolean',
        ], [
            'name.unique' => 'A category with this name already exists.',
        ]);

        $updated = $this->menuService->updateCategory($category, $validated);

        return ApiResponse::success($updated);
    }

    public function destroyCategory(string $id): JsonResponse
    {
        $category = MenuCategory::findOrFail($id);
        $this->menuService->deleteCategory($category);

        return ApiResponse::success(['message' => 'Category deleted successfully.']);
    }

    public function items(): JsonResponse
    {
        $items = $this->menuService->getItems();

        return ApiResponse::success($items);
    }

    public function show(string $id): JsonResponse
    {
        $item = $this->menuService->getMenuItem($id);

        return ApiResponse::success($item);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => 'required|uuid|exists:menu_categories,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'price' => 'required|numeric|min:0|max:10000000',
            'is_available' => 'nullable|boolean',
            'is_addon' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|string',
            'variants.*.name' => 'required_with:variants|string',
            'variants.*.price_override' => 'nullable|numeric|min:0|max:10000000',
            'variants.*.sort_order' => 'nullable|integer',
            'add_ons' => 'nullable|array',
            'add_ons.*.id' => 'nullable|string',
            'add_ons.*.addon_item_id' => 'nullable|string',
            'add_ons.*.name' => 'required_with:add_ons|string',
            'add_ons.*.price' => 'nullable|numeric|min:0|max:10000000',
            'add_ons.*.is_available' => 'nullable|boolean',
            'aliases' => 'nullable|array',
            'aliases.*' => 'string|max:255',
            'ingredients' => 'nullable|array',
            'ingredients.*' => 'string|max:255',
            'spice_level' => 'nullable|string|max:50',
            'dietary_type' => 'nullable|string|max:50',
            'serving_size' => 'nullable|string|max:100',
            'prep_time_minutes' => 'nullable|integer|min:0',
            'aiDetails' => 'nullable|array',
        ], self::PRICE_MESSAGES);

        if ($request->has('aiDetails') && is_array($request->input('aiDetails'))) {
            $ai = $request->input('aiDetails');
            if (! array_key_exists('aliases', $validated) && array_key_exists('aliases', $ai)) {
                $validated['aliases'] = $ai['aliases'];
            }
            if (! array_key_exists('ingredients', $validated) && array_key_exists('ingredients', $ai)) {
                $validated['ingredients'] = $ai['ingredients'];
            }
            if (! array_key_exists('spice_level', $validated) && array_key_exists('spiceLevel', $ai)) {
                $validated['spice_level'] = $ai['spiceLevel'];
            }
            if (! array_key_exists('dietary_type', $validated) && array_key_exists('dietaryType', $ai)) {
                $validated['dietary_type'] = $ai['dietaryType'];
            }
            if (! array_key_exists('serving_size', $validated) && array_key_exists('servingSize', $ai)) {
                $validated['serving_size'] = $ai['servingSize'];
            }
            if (! array_key_exists('prep_time_minutes', $validated) && array_key_exists('prepTimeMinutes', $ai)) {
                $validated['prep_time_minutes'] = $ai['prepTimeMinutes'];
            }
            if (! array_key_exists('variants', $validated) && array_key_exists('variants', $ai)) {
                $validated['variants'] = $ai['variants'];
            }
            if (! array_key_exists('add_ons', $validated) && array_key_exists('addOns', $ai)) {
                $validated['add_ons'] = $ai['addOns'];
            }
        }

        $item = $this->menuService->createMenuItem($validated);

        return ApiResponse::success($item, [], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $item = $this->menuService->getMenuItem($id);

        $validated = $request->validate([
            'category_id' => 'sometimes|uuid|exists:menu_categories,id',
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'price' => 'sometimes|numeric|min:0|max:10000000',
            'is_available' => 'sometimes|boolean',
            'is_addon' => 'sometimes|boolean',
            'sort_order' => 'sometimes|integer',
            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|string',
            'variants.*.name' => 'required_with:variants|string',
            'variants.*.price_override' => 'nullable|numeric|min:0|max:10000000',
            'variants.*.sort_order' => 'nullable|integer',
            'add_ons' => 'nullable|array',
            'add_ons.*.id' => 'nullable|string',
            'add_ons.*.addon_item_id' => 'nullable|string',
            'add_ons.*.name' => 'required_with:add_ons|string',
            'add_ons.*.price' => 'nullable|numeric|min:0|max:10000000',
            'add_ons.*.is_available' => 'nullable|boolean',
            'aliases' => 'nullable|array',
            'aliases.*' => 'string|max:255',
            'ingredients' => 'nullable|array',
            'ingredients.*' => 'string|max:255',
            'spice_level' => 'nullable|string|max:50',
            'dietary_type' => 'nullable|string|max:50',
            'serving_size' => 'nullable|string|max:100',
            'prep_time_minutes' => 'nullable|integer|min:0',
            'updated_at' => 'nullable|string',
            'last_updated_at' => 'nullable|string',
            'aiDetails' => 'nullable|array',
        ], self::PRICE_MESSAGES);

        if ($request->has('aiDetails') && is_array($request->input('aiDetails'))) {
            $ai = $request->input('aiDetails');
            if (! array_key_exists('aliases', $validated) && array_key_exists('aliases', $ai)) {
                $validated['aliases'] = $ai['aliases'];
            }
            if (! array_key_exists('ingredients', $validated) && array_key_exists('ingredients', $ai)) {
                $validated['ingredients'] = $ai['ingredients'];
            }
            if (! array_key_exists('spice_level', $validated) && array_key_exists('spiceLevel', $ai)) {
                $validated['spice_level'] = $ai['spiceLevel'];
            }
            if (! array_key_exists('dietary_type', $validated) && array_key_exists('dietaryType', $ai)) {
                $validated['dietary_type'] = $ai['dietaryType'];
            }
            if (! array_key_exists('serving_size', $validated) && array_key_exists('servingSize', $ai)) {
                $validated['serving_size'] = $ai['servingSize'];
            }
            if (! array_key_exists('prep_time_minutes', $validated) && array_key_exists('prepTimeMinutes', $ai)) {
                $validated['prep_time_minutes'] = $ai['prepTimeMinutes'];
            }
        }

        $updated = $this->menuService->updateMenuItem($item, $validated);

        return ApiResponse::success($updated);
    }

    public function destroy(string $id): JsonResponse
    {
        $item = $this->menuService->getMenuItem($id);
        $this->menuService->deleteMenuItem($item);

        return ApiResponse::success(['message' => 'Menu item deleted successfully.']);
    }

    public function bulkDestroyCategories(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'string',
        ]);

        $deletedCount = $this->menuService->bulkDeleteCategories($validated['ids']);

        return ApiResponse::success([
            'message' => "Successfully deleted {$deletedCount} categories.",
            'deleted_count' => $deletedCount,
        ]);
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'string',
        ]);

        $deletedCount = $this->menuService->bulkDeleteMenuItems($validated['ids']);

        return ApiResponse::success([
            'message' => "Successfully deleted {$deletedCount} items.",
            'deleted_count' => $deletedCount,
        ]);
    }

    public function detachAddOn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'addon_id' => 'required|string',
            'parent_item_id' => 'nullable|string',
        ]);

        $deletedCount = $this->menuService->detachAddOn($validated['addon_id'], $validated['parent_item_id'] ?? null);

        return ApiResponse::success([
            'message' => "Successfully detached add-on relationship ({$deletedCount} affected).",
            'deleted_count' => $deletedCount,
        ]);
    }

    public function attachAddOn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'addon_item_id' => 'required|string',
            'parent_item_ids' => 'required|array|min:1',
            'parent_item_ids.*' => 'required|string',
        ]);

        $result = $this->menuService->attachAddOn($validated['addon_item_id'], $validated['parent_item_ids']);

        return ApiResponse::success($result);
    }

    public function bulkImport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string',
            'items.*.price' => 'required|numeric|min:0|max:10000000',
            'items.*.category_id' => 'nullable|string',
            'items.*.categoryName' => 'nullable|string',
            'items.*.description' => 'nullable|string',
            'items.*.is_available' => 'nullable|boolean',
            'items.*.is_addon' => 'nullable|boolean',
            'items.*.sort_order' => 'nullable|integer',
            'items.*.variants' => 'nullable|array',
            'items.*.variants.*.id' => 'nullable|string',
            'items.*.variants.*.name' => 'required_with:items.*.variants|string',
            'items.*.variants.*.price_override' => 'nullable|numeric|min:0|max:10000000',
            'items.*.variants.*.price' => 'nullable|numeric|min:0|max:10000000',
            'items.*.variants.*.sort_order' => 'nullable|integer',
            'items.*.add_ons' => 'nullable|array',
            'items.*.add_ons.*.id' => 'nullable|string',
            'items.*.add_ons.*.addon_item_id' => 'nullable|string',
            'items.*.add_ons.*.name' => 'required_with:items.*.add_ons|string|max:255',
            // An add-on that is not an existing menu item needs the price the owner saw: none is ever saved at 0 by default.
            'items.*.add_ons.*.price' => 'nullable|numeric|min:0|max:10000000|required_without:items.*.add_ons.*.addon_item_id',
            'items.*.add_ons.*.is_available' => 'nullable|boolean',
            // Link to the menu item of this name, also one created by this same import (its real price is used).
            'items.*.add_ons.*.link' => 'nullable|boolean',
            'items.*.aliases' => 'nullable|array',
            'items.*.aliases.*' => 'string|max:255',
            'items.*.ingredients' => 'nullable|array',
            'items.*.ingredients.*' => 'string|max:255',
            'items.*.spice_level' => 'nullable|string|max:50',
            'items.*.dietary_type' => 'nullable|string|max:50',
            'items.*.serving_size' => 'nullable|string|max:100',
            'items.*.prep_time_minutes' => 'nullable|integer|min:0',
            'items.*.aiDetails' => 'nullable|array',
        ], self::PRICE_MESSAGES);

        foreach ($validated['items'] as &$item) {
            if (isset($item['aiDetails']) && is_array($item['aiDetails'])) {
                $ai = $item['aiDetails'];
                if (! array_key_exists('aliases', $item) && array_key_exists('aliases', $ai)) {
                    $item['aliases'] = $ai['aliases'];
                }
                if (! array_key_exists('ingredients', $item) && array_key_exists('ingredients', $ai)) {
                    $item['ingredients'] = $ai['ingredients'];
                }
                if (! array_key_exists('spice_level', $item) && array_key_exists('spiceLevel', $ai)) {
                    $item['spice_level'] = $ai['spiceLevel'];
                }
                if (! array_key_exists('dietary_type', $item) && array_key_exists('dietaryType', $ai)) {
                    $item['dietary_type'] = $ai['dietaryType'];
                }
                if (! array_key_exists('serving_size', $item) && array_key_exists('servingSize', $ai)) {
                    $item['serving_size'] = $ai['servingSize'];
                }
                if (! array_key_exists('prep_time_minutes', $item) && (array_key_exists('prepTimeMinutes', $ai) || array_key_exists('prep_time_minutes', $ai))) {
                    $item['prep_time_minutes'] = $ai['prepTimeMinutes'] ?? $ai['prep_time_minutes'];
                }
            }
        }
        unset($item);

        $created = $this->menuService->bulkImportMenuItems($validated['items'], $validated['idempotency_key'] ?? null);

        return ApiResponse::success([
            'message' => 'Successfully imported '.count($created).' items.',
            'items' => $created,
        ]);
    }

    public function deleteAddOnByName(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string',
        ]);

        $deletedCount = $this->menuService->deleteAddOnByName($validated['name']);

        return ApiResponse::success([
            'message' => "Successfully deleted add-on '{$validated['name']}' from {$deletedCount} menu items.",
            'deleted_count' => $deletedCount,
        ]);
    }
}
