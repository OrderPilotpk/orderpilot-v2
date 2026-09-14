<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Services\MenuService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RestaurantMenuController extends Controller
{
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
        $businessId = \App\Domain\MultiTenancy\CurrentBusinessResolver::id()
            ?? auth()->user()?->businesses()->first()?->id
            ?? auth()->user()?->business_id
            ?? \App\Models\Business::first()?->id;

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                \Illuminate\Validation\Rule::unique('menu_categories', 'name')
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
        $category = \App\Models\MenuCategory::findOrFail($id);
        $businessId = $category->business_id;

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'string',
                'max:255',
                \Illuminate\Validation\Rule::unique('menu_categories', 'name')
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
        $category = \App\Models\MenuCategory::findOrFail($id);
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
            'price' => 'required|numeric|min:0',
            'image_url' => 'nullable|url',
            'is_available' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
            'variants' => 'nullable|array',
            'variants.*.name' => 'required_with:variants|string',
            'variants.*.price_override' => 'nullable|numeric|min:0',
            'variants.*.sort_order' => 'nullable|integer',
            'add_ons' => 'nullable|array',
            'add_ons.*.name' => 'required_with:add_ons|string',
            'add_ons.*.price' => 'nullable|numeric|min:0',
            'add_ons.*.is_available' => 'nullable|boolean',
        ]);

        $item = $this->menuService->createMenuItem($validated);

        return ApiResponse::success($item, [], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $item = $this->menuService->getMenuItem($id);

        $validated = $request->validate([
            'category_id' => 'sometimes|uuid|exists:menu_categories,id',
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'price' => 'sometimes|numeric|min:0',
            'image_url' => 'nullable|url',
            'is_available' => 'sometimes|boolean',
            'sort_order' => 'sometimes|integer',
        ]);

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
}
