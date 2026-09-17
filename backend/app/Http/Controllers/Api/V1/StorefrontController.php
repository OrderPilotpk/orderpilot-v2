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

        $meta = $business->metadata ?? [];

        // 1. Restaurant Summary
        $restaurant = [
            'id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'phone' => $business->phone ?? '',
            'currency' => $business->currency ?? 'PKR',
            'currencyLabel' => $business->currency === 'USD' ? '$' : 'Rs.',
            'address' => $meta['address'] ?? 'DHA Phase 5, Karachi',
            'rating' => (float) ($meta['rating'] ?? 4.8),
            'isOpen' => (bool) ($meta['is_open'] ?? true),
            'imageUrl' => $meta['logo_url'] ?? $meta['banner_url'] ?? 'https://images.unsplash.com/photo-1513104890138-7c749659a591?auto=format&fit=crop&w=900&q=80',
            'heroImageUrl' => $meta['banner_url'] ?? $meta['logo_url'] ?? 'https://images.unsplash.com/photo-1513104890138-7c749659a591?auto=format&fit=crop&w=900&q=80',
            'deliveryFee' => (float) ($meta['delivery_fee'] ?? 150),
            'minOrder' => (float) ($meta['min_order'] ?? 500),
            'bankDetails' => $meta['bank_details'] ?? [
                'bankName' => 'Meezan Bank',
                'accountTitle' => $business->name,
                'accountNumber' => '0217-0104567890',
                'iban' => 'PK15MEZN0002170104567890',
            ],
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
            $variants = $item->variants->map(function ($v) {
                return [
                    'id' => (string) $v->id,
                    'name' => $v->name,
                    'price' => (float) ($v->price_override ?? 0),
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
                'imageUrl' => $item->image_url ?: 'https://images.unsplash.com/photo-1565299624946-b28f40a0ae38?auto=format&fit=crop&w=900&q=80',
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
                    'imageUrl' => 'https://images.unsplash.com/photo-1513104890138-7c749659a591?auto=format&fit=crop&w=900&q=80',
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
