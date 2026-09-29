<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuFlyer;
use App\Models\MenuItem;

class CatalogSearchService
{
    /**
     * Authoritative menu item search used across Native AI and HTTP Tool routes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $businessId, string $query = '', ?string $category = null, int $limit = 10): array
    {
        $limit = min(max($limit, 1), 50);

        $itemsQuery = MenuItem::where('business_id', $businessId)
            ->with(['category', 'variants', 'addOns']);

        $query = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $query));
        if (!empty($query)) {
            $words = array_filter(explode(' ', $query), fn ($w) => mb_strlen(trim($w)) >= 2);
            $itemsQuery->where(function ($q) use ($query, $words) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('description', 'like', "%{$query}%")
                  ->orWhere('aliases', 'like', "%{$query}%")
                  ->orWhereHas('addOns', function ($aq) use ($query, $words) {
                      $aq->where('name', 'like', "%{$query}%");
                      foreach ($words as $w) {
                          $aq->orWhere('name', 'like', "%{$w}%");
                      }
                  });
                foreach ($words as $w) {
                    $q->orWhere('name', 'like', "%{$w}%")
                      ->orWhere('aliases', 'like', "%{$w}%");
                }
            });
        }

        if (!empty($category)) {
            $itemsQuery->whereHas('category', function ($q) use ($category) {
                $q->where('name', 'like', "%{$category}%");
            });
        }

        return $itemsQuery->limit($limit)->get()->map(function (MenuItem $item) {
            return [
                'id' => (string) $item->id,
                'name' => (string) $item->name,
                'description' => (string) ($item->description ?? ''),
                'price' => (float) $item->price,
                'category' => $item->category?->name ?? 'General',
                'is_available' => (bool) $item->is_available,
                'aliases' => $item->aliases ?? [],
                'ingredients' => $item->ingredients ?? [],
                'spice_level' => $item->spice_level ?? null,
                'dietary_type' => $item->dietary_type ?? null,
                'serving_size' => $item->serving_size ?? null,
                'prep_time_minutes' => $item->prep_time_minutes !== null ? (int) $item->prep_time_minutes : null,
                'variants' => $item->variants->filter(fn ($v) => $v->is_available !== false)->map(fn ($v) => [
                    'id' => (string) $v->id,
                    'name' => (string) $v->name,
                    'price' => (float) ($v->price_override ?? $item->price),
                ])->values()->all(),
                'add_ons' => $item->addOns->map(fn ($a) => [
                    'id' => (string) $a->id,
                    'name' => (string) $a->name,
                    'price' => (float) $a->price,
                    'is_available' => (bool) $a->is_available,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Search configured restaurant add-ons by name and identify their parent menu item.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchAddOns(string $businessId, string $query = '', int $limit = 10): array
    {
        $query = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $query));
        if (empty($query)) {
            return [];
        }

        $words = array_filter(explode(' ', $query), fn ($w) => mb_strlen(trim($w)) >= 2);

        // Respect parent item availability (P0-63)
        $addOnsQuery = \App\Models\MenuItemAddOn::where('business_id', $businessId)
            ->where('is_available', true)
            ->whereHas('item', function ($iq) {
                $iq->where('is_available', true);
            })
            ->with(['item.category']);

        $addOnsQuery->where(function ($q) use ($query, $words) {
            $q->where('name', 'like', "%{$query}%");
            foreach ($words as $w) {
                $q->orWhere('name', 'like', "%{$w}%");
            }
        });

        return $addOnsQuery->limit($limit)->get()->map(function (\App\Models\MenuItemAddOn $addon) {
            return [
                'id' => (string) $addon->id,
                'name' => (string) $addon->name,
                'price' => (float) $addon->price,
                'is_available' => (bool) $addon->is_available,
                'parent_item_id' => (string) ($addon->item?->id ?? $addon->item_id),
                'parent_item_name' => (string) ($addon->item?->name ?? 'Unknown Item'),
                'parent_item_price' => (float) ($addon->item?->price ?? 0),
                'is_addon' => true,
            ];
        })->values()->all();
    }

    /**
     * Compact catalog browse grouped by categories with Menu Flyer image fallback to text menu.
     *
     * @return array<string, mixed>
     */
    public function browse(string $businessId, ?string $category = null): array
    {
        $query = MenuItem::where('business_id', $businessId)
            ->where('is_available', true)
            ->with(['category', 'variants', 'addOns']);

        if (!empty($category)) {
            $query->whereHas('category', function ($q) use ($category) {
                $q->where('name', 'like', "%{$category}%");
            });
        }

        $items = $query->get();

        $grouped = [];
        foreach ($items->groupBy(fn ($i) => $i->category?->name ?? 'Specialties') as $catName => $catItems) {
            $grouped[] = [
                'name' => (string) $catName,
                'items' => $catItems->map(fn (MenuItem $item) => [
                    'id' => (string) $item->id,
                    'name' => (string) $item->name,
                    'price' => (float) $item->price,
                    'description' => (string) ($item->description ?? ''),
                    'is_available' => (bool) $item->is_available,
                    'spice_level' => $item->spice_level ?? null,
                    'dietary_type' => $item->dietary_type ?? null,
                    'serving_size' => $item->serving_size ?? null,
                    'prep_time_minutes' => $item->prep_time_minutes !== null ? (int) $item->prep_time_minutes : null,
                    'variants' => $item->variants->filter(fn ($v) => $v->is_available !== false)->map(fn ($v) => [
                        'id' => (string) $v->id,
                        'name' => (string) $v->name,
                        'price' => (float) ($v->price_override ?? $item->price),
                    ])->values()->all(),
                    'add_ons' => $item->addOns->where('is_available', true)->map(fn ($a) => [
                        'id' => (string) $a->id,
                        'name' => (string) $a->name,
                        'price' => (float) $a->price,
                        'is_available' => (bool) $a->is_available,
                    ])->values()->all(),
                ])->values()->all(),
            ];
        }

        // Fetch uploaded menu flyers for business (verified persistent storage)
        $flyerService = app(MenuFlyerService::class);
        $flyers = $flyerService->getUsableFlyers($businessId);

        $hasFlyers = $flyers->count() > 0;

        $flyerImages = $flyers->map(fn ($f) => [
            'id' => (string) $f->id,
            'name' => (string) $f->original_name,
            'url' => (string) $f->file_url,
            'storage_disk' => (string) ($f->storage_disk ?: 's3'),
            'file_path' => (string) $f->file_path,
            'mime_type' => (string) $f->mime_type,
            'extension' => (string) $f->extension,
            'media_type' => $flyerService->normalizeMediaType($f->extension, $f->mime_type),
            'file_size' => (int) $f->file_size,
        ])->values()->all();

        // Fetch active deals & combos grouped by group_name with serving fields (P0-64)
        $deals = \App\Models\MenuDeal::where('business_id', $businessId)
            ->where('is_available', true)
            ->with(['items.menuItem'])
            ->get();

        $groupedDeals = [];
        foreach ($deals->groupBy(fn ($d) => $d->group_name ?: 'Special Deals') as $groupName => $groupDeals) {
            $groupedDeals[] = [
                'group_name' => (string) $groupName,
                'deals' => $groupDeals->map(function (\App\Models\MenuDeal $deal) {
                    $itemSummary = $deal->items->map(fn ($i) => "{$i->quantity}x " . ($i->menuItem?->name ?? 'Item'))->implode(', ');
                    $savings = ($deal->original_price && $deal->original_price > $deal->price) ? round($deal->original_price - $deal->price, 2) : 0;
                    return [
                        'id' => (string) $deal->id,
                        'name' => (string) $deal->name,
                        'price' => (float) $deal->price,
                        'original_price' => $deal->original_price ? (float) $deal->original_price : null,
                        'savings' => (float) $savings,
                        'serves_min' => $deal->serves_min,
                        'serves_max' => $deal->serves_max,
                        'serving_label' => $deal->serving_label,
                        'description' => (string) ($deal->description ?: $itemSummary),
                        'items_included' => $itemSummary,
                        'aliases' => $deal->ai_aliases ?? [],
                    ];
                })->values()->all(),
            ];
        }

        $totalItems = $items->count();
        $totalDeals = $deals->count();
        $isEmpty = !$hasFlyers && $totalItems === 0 && $totalDeals === 0;
        $catalogStatus = $isEmpty ? 'empty' : 'available';

        if ($isEmpty) {
            $formattedTextMenu = null;
            $instruction = "The restaurant catalog is currently empty (0 available items, 0 available deals, 0 menu flyers). Inform the customer clearly and politely that the menu is currently unavailable. Do NOT recommend any items, state 'yeh raha menu', or suggest menu media was sent.";
        } else {
            // Generate clean formatted text menu as fallback or reference
            $textMenuLines = ["📜 *Menu Catalog*\n"];

            if (!empty($groupedDeals)) {
                $textMenuLines[] = "🔥 *SPECIAL DEALS & COMBO OFFERS*";
                foreach ($groupedDeals as $g) {
                    $textMenuLines[] = "--- *" . $g['group_name'] . "* ---";
                    foreach ($g['deals'] as $d) {
                        $savingsText = $d['savings'] > 0 ? " (Save PKR " . number_format($d['savings'], 0) . "!)" : "";
                        $textMenuLines[] = "• *" . $d['name'] . "* - PKR " . number_format($d['price'], 0) . $savingsText;
                        $textMenuLines[] = "  Includes: _" . $d['items_included'] . "_";
                    }
                    $textMenuLines[] = "";
                }
            }

            foreach ($grouped as $cat) {
                $textMenuLines[] = "*" . $cat['name'] . "*";
                foreach ($cat['items'] as $it) {
                    $priceStr = "PKR " . number_format($it['price'], 0);
                    $line = "• " . $it['name'] . " - " . $priceStr;
                    if (!empty($it['description'])) {
                        $line .= "\n  _" . $it['description'] . "_";
                    }
                    $textMenuLines[] = $line;
                }
                $textMenuLines[] = "";
            }
            $formattedTextMenu = trim(implode("\n", $textMenuLines));

            $instruction = $hasFlyers
                ? "Uploaded flyer image(s) are available. Share the flyer image URLs with the customer so they can view the visual menu."
                : "No menu flyers uploaded. Share the text_menu directly with the customer.";
        }

        return [
            'catalog_status' => $catalogStatus,
            'has_flyer_images' => $hasFlyers,
            'flyer_count' => $flyers->count(),
            'flyer_images' => $flyerImages,
            'text_menu' => $formattedTextMenu,
            'total_items' => $totalItems,
            'total_deals' => $totalDeals,
            'categories' => $grouped,
            'deal_groups' => $groupedDeals,
            'instruction' => $instruction,
        ];
    }
}
