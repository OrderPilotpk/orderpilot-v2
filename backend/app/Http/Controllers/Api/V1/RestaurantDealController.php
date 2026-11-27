<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\MenuDealService;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RestaurantDealController extends Controller
{
    public function __construct(
        private readonly MenuDealService $dealService
    ) {}

    private function getBusinessId(): string
    {
        return CurrentBusinessResolver::id()
            ?? auth()->user()?->business_id
            ?? throw new \RuntimeException('Business ID could not be resolved.');
    }

    public function index(): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $deals = $this->dealService->getDeals($businessId);

        return ApiResponse::success($deals);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'group_name' => ['nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'original_price' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'is_available' => ['nullable', 'boolean'],
            'ai_aliases' => ['nullable', 'array'],
            'ai_aliases.*' => ['string'],
            'items' => ['nullable', 'array'],
            'items.*.menu_item_id' => ['required', 'string', 'exists:menu_items,id'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.special_instructions' => ['nullable', 'string'],
        ], [
            'price.max' => 'The deal price cannot be more than Rs. 10,000,000.',
            'original_price.max' => 'The original price cannot be more than Rs. 10,000,000.',
        ]);

        $businessId = $this->getBusinessId();
        $deal = $this->dealService->createDeal($businessId, $validated);

        return ApiResponse::success($deal, status: 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'group_name' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'original_price' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'is_available' => ['nullable', 'boolean'],
            'ai_aliases' => ['nullable', 'array'],
            'ai_aliases.*' => ['string'],
            'items' => ['nullable', 'array'],
            'items.*.menu_item_id' => ['required', 'string', 'exists:menu_items,id'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.special_instructions' => ['nullable', 'string'],
        ], [
            'price.max' => 'The deal price cannot be more than Rs. 10,000,000.',
            'original_price.max' => 'The original price cannot be more than Rs. 10,000,000.',
        ]);

        $businessId = $this->getBusinessId();
        $deal = $this->dealService->updateDeal($businessId, $id, $validated);

        return ApiResponse::success($deal);
    }

    public function destroy(string $id): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $this->dealService->deleteDeal($businessId, $id);

        return ApiResponse::success(['message' => 'Deal deleted successfully']);
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['string'],
        ]);

        $businessId = $this->getBusinessId();
        $count = $this->dealService->bulkDeleteDeals($businessId, $validated['ids']);

        return ApiResponse::success(['message' => "{$count} deals deleted successfully", 'count' => $count]);
    }

    public function toggleAvailability(string $id): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $deal = $this->dealService->toggleAvailability($businessId, $id);

        return ApiResponse::success($deal);
    }

    public function renameGroup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'old_group' => ['required', 'string'],
            'new_group' => ['required', 'string', 'max:100'],
        ]);

        $businessId = $this->getBusinessId();
        $count = $this->dealService->renameGroup($businessId, $validated['old_group'], $validated['new_group']);

        return ApiResponse::success(['message' => "Renamed group across {$count} deals", 'count' => $count]);
    }

    public function deleteGroup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'group_name' => ['required', 'string'],
            'delete_deals' => ['nullable', 'boolean'],
        ]);

        $businessId = $this->getBusinessId();
        $count = $this->dealService->deleteGroup(
            $businessId,
            $validated['group_name'],
            (bool) ($validated['delete_deals'] ?? false)
        );

        return ApiResponse::success(['message' => "Processed group deletion across {$count} deals", 'count' => $count]);
    }

    public function indexGroups(): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $groups = $this->dealService->getDealGroups($businessId);

        return ApiResponse::success($groups);
    }

    public function storeGroup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        $businessId = $this->getBusinessId();
        $groupName = $this->dealService->createDealGroup($businessId, $validated['name']);

        return ApiResponse::success(['name' => $groupName], [], 201);
    }
}
