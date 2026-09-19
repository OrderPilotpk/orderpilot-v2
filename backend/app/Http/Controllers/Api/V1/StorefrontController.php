<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StorefrontController extends Controller
{
    /**
     * Get the public storefront catalog (restaurant info, categories, items, and deals).
     */
    public function menu(string $slug): JsonResponse
    {
        $business = Business::where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if (!$business) {
            return ApiResponse::error('NOT_FOUND', 'Restaurant not found or inactive', 404);
        }

        $profileService = app(\App\Services\BusinessProfileService::class);
        $hoursService = app(\App\Services\BusinessOperatingHoursService::class);
        $paymentService = app(\App\Services\BusinessPaymentMethodService::class);

        $profile = $profileService->resolve($business);
        $hours = $hoursService->resolve($business);
        $payments = $paymentService->resolve($business);

        $meta = $business->metadata ?? [];

        // 1. Restaurant Summary (Canonical source of truth)
        $restaurant = [
            'id' => $business->id,
            'name' => $profile['name'],
            'slug' => $business->slug,
            'phone' => $profile['phone'] ?? '',
            'currency' => $profile['currency'],
            'currencyLabel' => $profile['currency'] === 'USD' ? '$' : 'Rs.',
            'address' => $profile['address'],
            'city' => $profile['city'],
            'area' => $profile['area'],
            'description' => $profile['description'],
            'rating' => isset($meta['rating']) && is_numeric($meta['rating']) ? (float) $meta['rating'] : null,
            'isOpen' => $hours['is_open'],
            'operatingStatus' => $hours['status'],
            'activeIntervalStart' => $hours['active_interval_start'] ?? null,
            'activeIntervalEnd' => $hours['active_interval_end'] ?? null,
            'nextOpen' => $hours['next_open'] ?? null,
            'imageUrl' => $profile['logo_url'],
            'heroImageUrl' => $meta['banner_url'] ?? $profile['logo_url'],
            'deliveryFee' => $profile['delivery_fee'],
            'minOrder' => $profile['min_order'],
            'paymentMethods' => $payments['methods'],
            'paymentInstructions' => $payments['instructions'],
        ];

        // 2. Categories with active item counts
        $categories = MenuCategory::where('business_id', $business->id)
            ->orderBy('sort_order')
            ->get();

        // 3. Products with variants and addons
        $items = MenuItem::where('business_id', $business->id)
            ->where('is_available', true)
            ->with(['variants', 'addOns'])
            ->orderBy('sort_order')
            ->get();

        $categoryCounts = $items->groupBy('category_id')->map->count();

        $formattedCategories = $categories->map(function ($cat) use ($categoryCounts) {
            return [
                'id' => (string) $cat->id,
                'name' => $cat->name,
                'itemCount' => $categoryCounts->get($cat->id, 0),
            ];
        })->values();

        $formattedProducts = $items->map(function ($item) {
            $variantNames = $item->variants->pluck('name')->toArray();
            $variants = $item->variants->map(function ($v) use ($item) {
                return [
                    'id' => (string) $v->id,
                    'name' => $v->name,
                    'price' => (float) ($v->price_override ?? $item->price),
                ];
            })->values();

            $addOns = $item->addOns->where('is_available', true)->map(function ($a) {
                return [
                    'id' => (string) $a->id,
                    'name' => $a->name,
                    'price' => (float) $a->price,
                ];
            })->values();

            return [
                'id' => (string) $item->id,
                'categoryId' => (string) $item->category_id,
                'name' => $item->name,
                'description' => $item->description ?? '',
                'price' => (float) $item->price,
                'imageUrl' => $item->image_url ?: null,
                'badge' => $item->spice_level ? ucfirst($item->spice_level) : null,
                'variations' => !empty($variantNames) ? $variantNames : null,
                'variants' => $variants,
                'addOns' => $addOns,
            ];
        })->values();

        // 4. Deals
        $deals = MenuDeal::where('business_id', $business->id)
            ->where('is_available', true)
            ->with('items')
            ->get()
            ->map(function ($deal) {
                return [
                    'id' => (string) $deal->id,
                    'title' => $deal->name,
                    'description' => $deal->description ?? '',
                    'price' => (float) $deal->price,
                    'originalPrice' => $deal->original_price ? (float) $deal->original_price : null,
                    'badge' => $deal->group_name ?: 'Special Deal',
                    'imageUrl' => $deal->image_url ?? null,
                    'products' => $deal->items->map(function ($di) {
                        return [
                            'id' => (string) $di->id,
                            'name' => $di->item_name,
                            'quantity' => (int) ($di->quantity ?? 1),
                        ];
                    })->values(),
                ];
            })->values();

        return ApiResponse::success([
            'restaurant' => $restaurant,
            'categories' => $formattedCategories,
            'products' => $formattedProducts,
            'deals' => $deals,
        ]);
    }
}
