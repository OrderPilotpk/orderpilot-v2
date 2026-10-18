<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuDeal;
use App\Models\MenuItem;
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
                $q->where('name', 'like', "%{$cleanQuery}%")
                    ->orWhere('description', 'like', "%{$cleanQuery}%")
                    ->orWhere('aliases', 'like', "%{$cleanQuery}%")
                    ->orWhereHas('addOns', function ($aq) use ($cleanQuery, $normalizedTokens) {
                        $aq->where('name', 'like', "%{$cleanQuery}%");
                        foreach ($normalizedTokens as $w) {
                            $aq->orWhere('name', 'like', "%{$w}%");
                        }
                    });
                foreach ($normalizedTokens as $w) {
                    $q->orWhere('name', 'like', "%{$w}%")
                        ->orWhere('aliases', 'like', "%{$w}%");
                }
            });
        }

        if (! empty($category)) {
            $itemsQuery->whereHas('category', function ($q) use ($category) {
                $q->where('name', 'like', "%{$category}%");
            });
        }

        // Fetch candidate matches from database up to 50
        $sqlCandidates = $itemsQuery->limit(50)->get();

        // If candidates < 50 and query is non-empty, also consider other business items for candidate matching
        if ($sqlCandidates->count() < 50 && ! empty($cleanQuery)) {
            $existingIds = $sqlCandidates->pluck('id')->all();
            $otherItems = MenuItem::where('business_id', $businessId)
                ->whereNotIn('id', $existingIds)
                ->with(['category', 'variants', 'addOns'])
                ->get();
            $candidates = $sqlCandidates->concat($otherItems);
        } else {
            $candidates = $sqlCandidates;
        }

        // Score and deterministically sort all candidate items
        $scored = $candidates->map(function (MenuItem $item) use ($cleanQuery, $normalizedTokens) {
            $score = ! empty($cleanQuery)
                ? $this->calculateItemMatchScore($item, $cleanQuery, $normalizedTokens)
                : ($item->is_available ? 50.0 : 0.0);

            return [
                'item' => $item,
                'score' => $score,
            ];
        })->filter(fn ($c) => empty($cleanQuery) || $c['score'] > 0);

        $sorted = $scored->sort(function ($a, $b) {
            // 1. Match score DESC
            if ($b['score'] !== $a['score']) {
                return $b['score'] <=> $a['score'];
            }
            // 2. Availability DESC (available first)
            $availA = $a['item']->is_available ? 1 : 0;
            $availB = $b['item']->is_available ? 1 : 0;
            if ($availB !== $availA) {
                return $availB <=> $availA;
            }
            // 3. Name ASC (alphabetical)
            $nameCmp = strcmp((string) $a['item']->name, (string) $b['item']->name);
            if ($nameCmp !== 0) {
                return $nameCmp;
            }
            // 4. UUID / ID ASC (stable tie-breaker)
            return strcmp((string) $a['item']->id, (string) $b['item']->id);
        })->values();

        $results = $sorted->slice(0, $limit);

        return $results->map(function (array $c) {
            /** @var MenuItem $item */
            $item = $c['item'];

            return [
                'id' => (string) $item->id,
                'name' => (string) $item->name,
                'description' => (string) ($item->description ?? ''),
                'price' => (float) $item->price,
                'match_score' => (float) $c['score'],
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
     * Compute a deterministic matching score between a menu item and search query.
     */
    public function calculateItemMatchScore(MenuItem $item, string $query, array $tokens): float
    {
        $cleanQuery = mb_strtolower(trim($query));
        $nameLower = mb_strtolower(trim($item->name));
        $aliases = array_map(fn ($a) => mb_strtolower(trim($a)), $item->aliases ?? []);

        // 1. Exact full name match
        if ($cleanQuery === $nameLower) {
            return 110.0;
        }

        // 2. Exact alias match
        if (in_array($cleanQuery, $aliases, true)) {
            return 95.0;
        }

        // 3. Substring containment
        $score = 0.0;
        if (str_contains($nameLower, $cleanQuery)) {
            $score += 90.0;
        } elseif (str_contains($cleanQuery, $nameLower)) {
            $score += 85.0;
        }

        foreach ($aliases as $alias) {
            if ($alias === '') {
                continue;
            }
            if (str_contains($alias, $cleanQuery) || str_contains($cleanQuery, $alias)) {
                $score = max($score, 80.0);
                break;
            }
        }

        // 4. Variant match boost
        if ($item->relationLoaded('variants') || isset($item->variants)) {
            foreach ($item->variants as $v) {
                if ($v->is_available === false) {
                    continue;
                }
                $vName = mb_strtolower(trim($v->name));
                if ($vName !== '' && str_contains($cleanQuery, $vName)) {
                    $score += 20.0;
                    break;
                }
            }
        }

        // 5. Category match boost
        $categoryName = $item->relationLoaded('category') && $item->category ? mb_strtolower(trim($item->category->name)) : '';
        if ($categoryName !== '' && (str_contains($cleanQuery, $categoryName) || str_contains($categoryName, $cleanQuery))) {
            $score += 15.0;
        }

        // 6. Token-level matching
        $itemTokens = array_filter(preg_split('/\s+/', $nameLower), fn ($w) => mb_strlen($w) >= 2);
        $matchedTokenCount = 0;
        foreach ($tokens as $token) {
            if (str_contains($nameLower, $token)) {
                $score += 15.0;
                $matchedTokenCount++;
                continue;
            }
            $aliasMatched = false;
            foreach ($aliases as $alias) {
                if (str_contains($alias, $token)) {
                    $score += 12.0;
                    $matchedTokenCount++;
                    $aliasMatched = true;
                    break;
                }
            }
            if ($aliasMatched) {
                continue;
            }

            foreach ($itemTokens as $it) {
                $len = max(mb_strlen($token), mb_strlen($it));
                if ($len >= 4 && levenshtein($token, $it) <= 1) {
                    $score += 10.0;
                    $matchedTokenCount++;
                    break;
                } elseif ($len >= 6 && levenshtein($token, $it) <= 2) {
                    $score += 7.0;
                    $matchedTokenCount++;
                    break;
                }
            }

            // Description match
            if (! empty($item->description) && str_contains(mb_strtolower($item->description), $token)) {
                $score += 5.0;
            }
        }

        // Query token coverage bonus
        if (! empty($tokens)) {
            $coverage = $matchedTokenCount / count($tokens);
            if ($coverage >= 0.99) {
                $score += 20.0;
            } elseif ($coverage >= 0.5) {
                $score += 10.0;
            }
        }

        return round($score, 2);
    }

    /**
     * Detect if a search result set is ambiguous (multiple close candidates without a dominant winner).
     *
     * @param array<int, array<string, mixed>> $scoredItems
     * @return array{is_ambiguous: bool, candidates: array<int, string>, prompt: ?string}
     */
    public function detectAmbiguity(array $scoredItems, string $query): array
    {
        if (count($scoredItems) < 2) {
            return ['is_ambiguous' => false, 'candidates' => [], 'prompt' => null];
        }

        $top = $scoredItems[0];
        $second = $scoredItems[1];

        $topScore = (float) ($top['match_score'] ?? 0);
        $secondScore = (float) ($second['match_score'] ?? 0);

        // If top item has an exact full match (>= 100), not ambiguous
        if ($topScore >= 100.0 && ($topScore - $secondScore) >= 15.0) {
            return ['is_ambiguous' => false, 'candidates' => [], 'prompt' => null];
        }

        // If top score >= 40 and margin between top and second is under 15 points
        if ($topScore >= 40.0 && ($topScore - $secondScore) < 15.0) {
            $ambiguousItems = array_slice(
                array_filter($scoredItems, fn ($i) => ($topScore - ((float) ($i['match_score'] ?? 0))) <= 15.0),
                0,
                4
            );
            $names = array_values(array_unique(array_map(fn ($i) => (string) $i['name'], $ambiguousItems)));
            if (count($names) > 1) {
                $prompt = sprintf(
                    "Multiple items match '%s' (%s). Please specify which one you'd like.",
                    $query,
                    implode(', ', $names)
                );

                return [
                    'is_ambiguous' => true,
                    'candidates' => $names,
                    'prompt' => $prompt,
                ];
            }
        }

        return ['is_ambiguous' => false, 'candidates' => [], 'prompt' => null];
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
            $q->where('name', 'like', "%{$query}%");
            foreach ($words as $w) {
                $q->orWhere('name', 'like', "%{$w}%");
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
        $query = MenuItem::where('business_id', $businessId)
            ->where('is_available', true)
            ->with(['category', 'variants', 'addOns']);

        if (! empty($category)) {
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

        $totalItems = $items->count();
        $totalDeals = $deals->count();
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
}
