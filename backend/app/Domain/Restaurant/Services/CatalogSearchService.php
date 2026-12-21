<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Support\CaseInsensitiveLike;
use App\Models\MenuItemAddOn;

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

        $cleanQuery = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $query));
        $normalizedTokens = [];
        if (! empty($cleanQuery)) {
            $rawWords = array_filter(explode(' ', mb_strtolower($cleanQuery)), fn ($w) => mb_strlen(trim($w)) >= 2);
            foreach ($rawWords as $rw) {
                $normalizedTokens[] = $rw;
                $expanded = $this->expandTypoVariations($rw);
                foreach ($expanded as $ex) {
                    $normalizedTokens[] = $ex;
                }
            }
            $normalizedTokens = array_values(array_unique($normalizedTokens));

            $itemsQuery->where(function ($q) use ($cleanQuery, $normalizedTokens) {
                CaseInsensitiveLike::where($q, 'name', $cleanQuery);
                CaseInsensitiveLike::where($q, 'description', $cleanQuery, 'or');
                CaseInsensitiveLike::where($q, 'aliases', $cleanQuery, 'or');
                $q->orWhereHas('addOns', function ($aq) use ($cleanQuery, $normalizedTokens) {
                    CaseInsensitiveLike::where($aq, 'name', $cleanQuery);
                    foreach ($normalizedTokens as $w) {
                        CaseInsensitiveLike::where($aq, 'name', $w, 'or');
                    }
                });
                foreach ($normalizedTokens as $w) {
                    CaseInsensitiveLike::where($q, 'name', $w, 'or');
                    CaseInsensitiveLike::where($q, 'aliases', $w, 'or');
                }
            });
        }

        if (! empty($category)) {
            $itemsQuery->whereHas('category', function ($q) use ($category) {
                CaseInsensitiveLike::where($q, 'name', $category);
            });
        }

        if (empty($cleanQuery)) {
            $results = $itemsQuery->limit($limit)->get();
        } else {
            // Every word of the query can match (a menu with 85 "chicken" pizzas matches "spicy chicken pieces" 85
            // times over), so take the matches, rank them best first, and only then keep the top few.
            $results = $itemsQuery->limit(400)->get()
                ->map(fn (MenuItem $item) => ['item' => $item, 'rank' => $this->rank($item, $cleanQuery, $normalizedTokens)])
                ->sortByDesc('rank')
                ->take($limit)
                ->pluck('item')
                ->values();
        }

        // If SQL search yielded 0 or very few results on a non-empty query, perform fuzzy candidate matching on business items
        if ($results->count() < $limit && ! empty($cleanQuery)) {
            $allItems = MenuItem::where('business_id', $businessId)
                ->with(['category', 'variants', 'addOns'])
                ->get();

            $existingIds = $results->pluck('id')->all();
            $fuzzyCandidates = [];

            foreach ($allItems as $item) {
                if (in_array($item->id, $existingIds, true)) {
                    continue;
                }

                $score = $this->calculateItemMatchScore($item, $cleanQuery, $normalizedTokens);
                if ($score >= 40) {
                    $fuzzyCandidates[] = ['item' => $item, 'score' => $score];
                }
            }

            usort($fuzzyCandidates, fn ($a, $b) => $b['score'] <=> $a['score']);

            foreach ($fuzzyCandidates as $fc) {
                if ($results->count() >= $limit) {
                    break;
                }
                $results->push($fc['item']);
            }
        }

        return $results->map(fn (MenuItem $item) => $this->itemRow($item))->values()->all();
    }

    /**
     * Categories named by the query ("beverages", "Beverage main kia hai", "drinks" for "Cold Drinks"), with their
     * available items, so asking for a category by name finds what it holds. Every word of the query, other than
     * common filler words, must be in the category name; singular and plural forms match.
     *
     * @return array<int, array{name: string, items: array<int, array<string, mixed>>}>
     */
    public function searchCategories(string $businessId, string $query, int $limit = 40): array
    {
        $words = $this->categoryWords($query);
        if ($words === []) {
            return [];
        }

        $matches = [];
        foreach (MenuCategory::where('business_id', $businessId)->get(['id', 'name']) as $category) {
            if (array_diff($words, $this->categoryWords((string) $category->name)) !== []) {
                continue;
            }
            $items = MenuItem::where('business_id', $businessId)
                ->where('category_id', $category->id)
                ->where('is_available', true)
                ->with(['category', 'variants', 'addOns'])
                ->orderBy('sort_order')
                ->limit($limit)
                ->get();
            if ($items->isNotEmpty()) {
                $matches[] = ['name' => (string) $category->name, 'items' => $items->map(fn (MenuItem $item) => $this->itemRow($item))->values()->all()];
            }
        }

        return $matches;
    }

    /** @return array<int, string> names of the categories that have at least one available item */
    public function categoryNames(string $businessId): array
    {
        return MenuCategory::where('business_id', $businessId)
            ->whereHas('items', fn ($q) => $q->where('business_id', $businessId)->where('is_available', true))
            ->orderBy('name')
            ->pluck('name')
            ->map(fn ($name) => (string) $name)
            ->values()
            ->all();
    }

    /** @return array<int, string> lower-case words of 3+ letters without a plural "s", filler words dropped */
    private function categoryWords(string $text): array
    {
        $filler = ['main', 'mein', 'mai', 'kia', 'kya', 'hai', 'hain', 'koi', 'kuch', 'aap', 'aur', 'wala', 'wali', 'walay', 'ka', 'ki', 'ke',
            'the', 'and', 'any', 'you', 'have', 'what', 'menu', 'please', 'plz', 'show', 'list', 'options', 'option', 'item', 'items'];
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (mb_strlen($word) < 3 || in_array($word, $filler, true)) {
                continue;
            }
            $words[] = preg_replace('/(?<=\p{L}{3})s$/u', '', $word);
        }

        return array_values(array_unique($words));
    }

    /** @return array<string, mixed> */
    private function itemRow(MenuItem $item): array
    {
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
    }

    /**
     * Expand common Roman Urdu and English transliterations/typos for catalog search.
     *
     * @return array<int, string>
     */
    public function expandTypoVariations(string $word): array
    {
        $map = [
            'biryni' => ['biryani', 'baryani'],
            'biryanii' => ['biryani'],
            'baryani' => ['biryani'],
            'filet' => ['fillet'],
            'fllet' => ['fillet'],
            'chiken' => ['chicken'],
            'chikn' => ['chicken'],
            'tika' => ['tikka'],
            'tikkah' => ['tikka'],
            'piza' => ['pizza'],
            'pizzza' => ['pizza'],
            'burgr' => ['burger'],
            'bargr' => ['burger'],
            'karahi' => ['karai', 'krahi', 'kadai'],
            'krahi' => ['karahi'],
            'karai' => ['karahi'],
            'kabab' => ['kebab', 'kabbab'],
            'kebab' => ['kabab'],
            'shawarma' => ['shwarma', 'shorma'],
            'shwarma' => ['shawarma'],
            'pratha' => ['paratha'],
            'paratha' => ['pratha'],
            'sandwich' => ['sandwitch'],
            'zinger' => ['zingr'],
            'zingr' => ['zinger'],
            'crispy' => ['krispy', 'crisp'],
            'krispy' => ['crispy'],
            'margarita' => ['margaritta'],
            'shake' => ['shek', 'sheik'],
            'roll' => ['rol'],
            'boti' => ['botti'],
        ];

        $lower = mb_strtolower(trim($word));
        return $map[$lower] ?? [];
    }

    /**
     * Compute a fuzzy matching score between a menu item and search query.
     */
    /** How well an item answers a query: the whole phrase in its name, or its exact name, beats scattered words. */
    private function rank(MenuItem $item, string $query, array $tokens): float
    {
        $name = mb_strtolower(trim($item->name));
        $phrase = mb_strtolower(trim($query));
        $words = array_values(array_filter(explode(' ', $phrase), fn ($w) => mb_strlen($w) >= 2));
        $inName = count(array_filter($words, fn ($w) => str_contains($name, $w)));

        return ($name === $phrase ? 400.0 : 0.0)
            + (str_contains($name, $phrase) ? 200.0 : 0.0)
            + ($inName * 40.0)
            + $this->calculateItemMatchScore($item, $query, $tokens);
    }

    private function calculateItemMatchScore(MenuItem $item, string $query, array $tokens): float
    {
        $nameLower = mb_strtolower(trim($item->name));
        $itemTokens = array_filter(preg_split('/\s+/', $nameLower), fn ($w) => mb_strlen($w) >= 2);
        $aliases = array_map(fn ($a) => mb_strtolower(trim($a)), $item->aliases ?? []);

        $score = 0.0;
        foreach ($tokens as $token) {
            if (str_contains($nameLower, $token)) {
                $score += 30.0;
                continue;
            }
            foreach ($aliases as $alias) {
                if (str_contains($alias, $token)) {
                    $score += 25.0;
                    break;
                }
            }
            foreach ($itemTokens as $it) {
                $len = max(mb_strlen($token), mb_strlen($it));
                if ($len >= 4 && levenshtein($token, $it) <= 1) {
                    $score += 20.0;
                    break;
                } elseif ($len >= 6 && levenshtein($token, $it) <= 2) {
                    $score += 15.0;
                    break;
                }
            }
        }

        return $score;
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
        $addOnsQuery = MenuItemAddOn::where('business_id', $businessId)
            ->where('is_available', true)
            ->whereHas('item', function ($iq) {
                $iq->where('is_available', true);
            })
            ->with(['item.category']);

        $addOnsQuery->where(function ($q) use ($query, $words) {
            CaseInsensitiveLike::where($q, 'name', $query);
            foreach ($words as $w) {
                CaseInsensitiveLike::where($q, 'name', $w, 'or');
            }
        });

        return $addOnsQuery->limit($limit)->get()->map(function (MenuItemAddOn $addon) {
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
        // The grouped menu is cached per business and category; a menu change refreshes it. Flyers are read
        // fresh below because their storage can change without touching the menu tables.
        $grouped = MenuCache::remember($businessId, 'browse:'.mb_strtolower(trim((string) $category)), fn () => $this->groupedMenu($businessId, $category));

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

        // Active deals and combos grouped by group_name, cached like the items.
        $groupedDeals = MenuCache::remember($businessId, 'browse-deals', fn () => $this->groupedDeals($businessId));

        $totalItems = array_sum(array_map(fn (array $cat) => count($cat['items']), $grouped));
        $totalDeals = array_sum(array_map(fn (array $group) => count($group['deals']), $groupedDeals));
        $isEmpty = ! $hasFlyers && $totalItems === 0 && $totalDeals === 0;
        $catalogStatus = $isEmpty ? 'empty' : 'available';

        if ($isEmpty) {
            $formattedTextMenu = null;
            $instruction = "The restaurant catalog is currently empty (0 available items, 0 available deals, 0 menu flyers). Inform the customer clearly and politely that the menu is currently unavailable. Do NOT recommend any items, state 'yeh raha menu', or suggest menu media was sent.";
        } else {
            // Generate clean formatted text menu as fallback or reference
            $textMenuLines = ["📜 *Menu Catalog*\n"];

            if (! empty($groupedDeals)) {
                $textMenuLines[] = '🔥 *SPECIAL DEALS & COMBO OFFERS*';
                foreach ($groupedDeals as $g) {
                    $textMenuLines[] = '--- *'.$g['group_name'].'* ---';
                    foreach ($g['deals'] as $d) {
                        $savingsText = $d['savings'] > 0 ? ' (Save PKR '.number_format($d['savings'], 0).'!)' : '';
                        $textMenuLines[] = '• *'.$d['name'].'* - PKR '.number_format($d['price'], 0).$savingsText;
                        $textMenuLines[] = '  Includes: _'.$d['items_included'].'_';
                    }
                    $textMenuLines[] = '';
                }
            }

            foreach ($grouped as $cat) {
                $textMenuLines[] = '*'.$cat['name'].'*';
                foreach ($cat['items'] as $it) {
                    $priceStr = 'PKR '.number_format($it['price'], 0);
                    $line = '• '.$it['name'].' - '.$priceStr;
                    if (! empty($it['description'])) {
                        $line .= "\n  _".$it['description'].'_';
                    }
                    $textMenuLines[] = $line;
                }
                $textMenuLines[] = '';
            }
            $formattedTextMenu = trim(implode("\n", $textMenuLines));

            $instruction = $hasFlyers
                ? 'Uploaded flyer image(s) are available. Share the flyer image URLs with the customer so they can view the visual menu.'
                : 'No menu flyers uploaded. Share the text_menu directly with the customer.';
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

    /** @return array<int, array<string, mixed>> available items grouped by category, with variants and add-ons */
    private function groupedMenu(string $businessId, ?string $category): array
    {
        $query = MenuItem::where('business_id', $businessId)
            ->where('is_available', true)
            ->with(['category', 'variants', 'addOns']);

        if (! empty($category)) {
            $query->whereHas('category', function ($q) use ($category) {
                CaseInsensitiveLike::where($q, 'name', $category);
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

        return $grouped;
    }

    /** @return array<int, array<string, mixed>> active deals grouped by group_name, with serving fields (P0-64) */
    private function groupedDeals(string $businessId): array
    {
        $deals = MenuDeal::where('business_id', $businessId)
            ->where('is_available', true)
            ->with(['items.menuItem'])
            ->get();

        $groupedDeals = [];
        foreach ($deals->groupBy(fn ($d) => $d->group_name ?: 'Special Deals') as $groupName => $groupDeals) {
            $groupedDeals[] = [
                'group_name' => (string) $groupName,
                'deals' => $groupDeals->map(function (MenuDeal $deal) {
                    $itemSummary = $deal->items->map(fn ($i) => "{$i->quantity}x ".($i->menuItem?->name ?? 'Item'))->implode(', ');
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

        return $groupedDeals;
    }
}
