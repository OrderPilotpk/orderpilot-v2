<?php

namespace App\Domain\AI\Services;

use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CustomerChoiceGrounder
{
    public const PENDING_CLARIFICATION_TTL_MINUTES = 15;

    /**
     * Resolve whether a valid variant is grounded in customer input or pending conversation state.
     *
     * @return array{variant: MenuItemVariant, preserved_quantity: ?int, source: string}|null
     */
    public function resolveGroundedVariant(
        MenuItem $menuItem,
        ?string $customerText,
        ?Conversation $conversation,
        ?string $attemptedVariantIdentifier = null
    ): ?array {
        $variants = ($menuItem->variants ?? collect())->filter(fn ($variant) => $variant->is_available !== false)->values();
        if ($variants->isEmpty()) {
            return null;
        }

        $pending = $conversation ? $this->getPendingClarification($conversation) : null;

        // 0. Programmatic / direct tool invocation without customer text context
        if ($customerText === null) {
            if (! empty($attemptedVariantIdentifier)) {
                $targetVariant = $variants->firstWhere('id', $attemptedVariantIdentifier)
                    ?? $variants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($attemptedVariantIdentifier));
                if ($targetVariant) {
                    return [
                        'variant' => $targetVariant,
                        'preserved_quantity' => null,
                        'source' => 'programmatic',
                    ];
                }
            }

            return null;
        }

        $cleanText = trim($customerText);

        // 1. Direct evidence in current inbound customer text
        if ($cleanText !== '') {
            foreach ($variants as $v) {
                if ($this->textMatchesVariant($cleanText, $v)) {
                    $vEscaped = preg_quote($v->name, '/');
                    if (preg_match('/(?:'.$vEscaped.')\s*(?:nahi|nahin|mat|na|cancel)/iu', $cleanText)
                        || preg_match('/(?:nahi|nahin|mat|na|bina|without)\s*(?:'.$vEscaped.')/iu', $cleanText)) {
                        continue;
                    }

                    $preservedQty = null;
                    if (
                        is_array($pending)
                        && ($pending['type'] ?? '') === 'variant_selection'
                        && (string) ($pending['menu_item_id'] ?? '') === (string) $menuItem->id
                    ) {
                        $preservedQty = isset($pending['quantity']) ? (int) $pending['quantity'] : null;
                    }

                    // Grounded in current customer message
                    return [
                        'variant' => $v,
                        'preserved_quantity' => $preservedQty,
                        'source' => 'customer_text',
                    ];
                }
            }
        }

        // 2. Check pending clarification in conversation metadata
        if (
            is_array($pending)
            && ($pending['type'] ?? '') === 'item_proposal'
            && (string) ($pending['menu_item_id'] ?? '') === (string) $menuItem->id
            && ! empty($pending['variant_id'])
        ) {
            $propVariant = $variants->firstWhere('id', $pending['variant_id'])
                ?? $variants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($pending['variant_id']));
            if ($propVariant) {
                return [
                    'variant' => $propVariant,
                    'preserved_quantity' => isset($pending['quantity']) ? (int) $pending['quantity'] : null,
                    'source' => 'pending_clarification',
                ];
            }
        }

        if (
            is_array($pending)
            && ($pending['type'] ?? '') === 'variant_selection'
            && (string) ($pending['menu_item_id'] ?? '') === (string) $menuItem->id
        ) {
            // If customer provided a selection in cleanText that matches a variant
            if ($cleanText !== '') {
                foreach ($variants as $v) {
                    if ($this->textMatchesVariant($cleanText, $v)) {
                        return [
                            'variant' => $v,
                            'preserved_quantity' => isset($pending['quantity']) ? (int) $pending['quantity'] : null,
                            'source' => 'pending_clarification',
                        ];
                    }
                }
            }

            // Or if the AI called with attemptedVariantIdentifier, verify whether cleanText matches that variant
            if (! empty($attemptedVariantIdentifier)) {
                $targetVariant = $variants->firstWhere('id', $attemptedVariantIdentifier)
                    ?? $variants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($attemptedVariantIdentifier));

                if ($targetVariant && $this->textMatchesVariant($cleanText, $targetVariant)) {
                    return [
                        'variant' => $targetVariant,
                        'preserved_quantity' => isset($pending['quantity']) ? (int) $pending['quantity'] : null,
                        'source' => 'pending_clarification',
                    ];
                }
            }
        }

        // 3. If customer is re-referring to an item already in their active cart with a variant and does not specify a different variant
        if ($conversation) {
            $cart = Cart::where('conversation_id', $conversation->id)->where('status', 'active')->with('items.variant')->first();
            if ($cart) {
                $existingCartItems = $cart->items->where('menu_item_id', $menuItem->id);
                if ($existingCartItems->count() === 1) {
                    $existingVariant = $existingCartItems->first()->variant;
                    if ($existingVariant && $variants->contains('id', $existingVariant->id)) {
                        $requestedDifferent = false;
                        if ($cleanText !== '') {
                            foreach ($variants->where('id', '!=', $existingVariant->id) as $otherV) {
                                if ($this->textMatchesVariant($cleanText, $otherV)) {
                                    $requestedDifferent = true;
                                    break;
                                }
                            }
                        }
                        if (! $requestedDifferent) {
                            return [
                                'variant' => $existingVariant,
                                'preserved_quantity' => null,
                                'source' => 'cart_existing_variant',
                            ];
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Pure read of pending clarification metadata.
     * NEVER clears, NEVER saves, and NEVER mutates the conversation.
     * Returns the pending array with validity metadata: active / expired / human_mode / unavailable_reference.
     */
    public function peekPendingClarification(Conversation $conversation): ?array
    {
        $metadata = $conversation->metadata ?? [];
        $pending = $metadata['pending_clarification'] ?? null;

        if (! is_array($pending)) {
            return null;
        }

        $businessId = (string) $conversation->business_id;
        $validity = 'active';

        // 1. Check human takeover mode
        if (($conversation->handling_mode ?? '') === 'human') {
            $validity = 'human_mode';
        } else {
            // 2. Check expiration (default 15 minutes TTL)
            $createdAt = isset($pending['created_at'])
                ? Carbon::parse($pending['created_at'])
                : null;

            if (! $createdAt || $createdAt->diffInMinutes(now()) >= self::PENDING_CLARIFICATION_TTL_MINUTES) {
                $validity = 'expired';
            } else {
                $type = $pending['type'] ?? '';

                switch ($type) {
                    case 'item_proposal':
                        $menuItemId = $pending['menu_item_id'] ?? null;
                        if (! $menuItemId || ! Str::isUuid($menuItemId)) {
                            $validity = 'unavailable_reference';
                        } else {
                            $menuItem = MenuItem::where('business_id', $businessId)->where('id', $menuItemId)->first();
                            if (! $menuItem || ! $menuItem->is_available) {
                                $validity = 'unavailable_reference';
                            } elseif (! empty($pending['variant_id'])) {
                                $variant = $menuItem->variants->firstWhere('id', $pending['variant_id']);
                                if (! $variant || $variant->is_available === false) {
                                    $validity = 'unavailable_reference';
                                }
                            }
                        }
                        break;

                    case 'variant_selection':
                        $menuItemId = $pending['menu_item_id'] ?? null;
                        if (! $menuItemId || ! Str::isUuid($menuItemId)) {
                            $validity = 'unavailable_reference';
                        } else {
                            $menuItem = MenuItem::where('business_id', $businessId)->where('id', $menuItemId)->first();
                            if (! $menuItem || ! $menuItem->is_available || $menuItem->variants->filter(fn ($variant) => $variant->is_available !== false)->isEmpty()) {
                                $validity = 'unavailable_reference';
                            }
                        }
                        break;

                    case 'item_selection':
                        $candidateIds = array_values(array_filter((array) ($pending['candidate_item_ids'] ?? []), fn ($id) => Str::isUuid($id)));
                        if (empty($candidateIds)) {
                            $validity = 'unavailable_reference';
                        } else {
                            $validCount = MenuItem::where('business_id', $businessId)
                                ->whereIn('id', $candidateIds)
                                ->where('is_available', true)
                                ->count();
                            if ($validCount === 0) {
                                $validity = 'unavailable_reference';
                            }
                        }
                        break;

                    case 'deal_selection':
                        $candidateIds = array_values(array_filter((array) ($pending['candidate_deal_ids'] ?? []), fn ($id) => Str::isUuid($id)));
                        if (empty($candidateIds)) {
                            $validity = 'unavailable_reference';
                        } else {
                            $validCount = MenuDeal::where('business_id', $businessId)
                                ->whereIn('id', $candidateIds)
                                ->where('is_available', true)
                                ->count();
                            if ($validCount === 0) {
                                $validity = 'unavailable_reference';
                            }
                        }
                        break;

                    case 'deal_option_selection':
                        $dealId = $pending['deal_id'] ?? null;
                        if (! $dealId || ! Str::isUuid($dealId)) {
                            $validity = 'unavailable_reference';
                        } else {
                            $deal = MenuDeal::where('business_id', $businessId)
                                ->where('id', $dealId)
                                ->where('is_available', true)
                                ->with(['items.menuItem.variants'])
                                ->first();

                            if (! $deal) {
                                $validity = 'unavailable_reference';
                            } else {
                                $targetItemId = $pending['pending_menu_item_id'] ?? $pending['menu_item_id'] ?? null;
                                if ($targetItemId) {
                                    $targetItem = Str::isUuid($targetItemId)
                                        ? MenuItem::where('business_id', $businessId)
                                            ->where('id', $targetItemId)
                                            ->where('is_available', true)
                                            ->first()
                                        : null;
                                    if (! $targetItem || $targetItem->variants->isEmpty()) {
                                        $validity = 'unavailable_reference';
                                    }
                                }
                                $resolved = $pending['resolved_selections'] ?? [];
                                if ($validity === 'active' && ! empty($resolved)) {
                                    foreach ($resolved as $itemId => $variantId) {
                                        $v = Str::isUuid($variantId)
                                            ? MenuItemVariant::whereHas('item', fn ($q) => $q->where('business_id', $businessId))
                                                ->where('id', $variantId)
                                                ->first()
                                            : null;
                                        if (! $v) {
                                            $validity = 'unavailable_reference';
                                            break;
                                        }
                                    }
                                }
                            }
                        }
                        break;

                    case 'addon_target_allocation':
                        $cart = Cart::where('conversation_id', $conversation->id)
                            ->where('business_id', $businessId)
                            ->first();
                        if (! $cart || $cart->items->isEmpty()) {
                            $validity = 'unavailable_reference';
                        }
                        break;

                    default:
                        break;
                }
            }
        }

        $pending['_validity'] = $validity;
        $pending['is_valid'] = ($validity === 'active');

        return $pending;
    }

    /**
     * Retrieve active pending clarification with strict TTL, human-mode, and catalog availability validation.
     * In production lifecycle, clears invalid/expired pending clarifications from the database.
     */
    public function getPendingClarification(Conversation $conversation): ?array
    {
        $peek = $this->peekPendingClarification($conversation);
        if (! $peek) {
            return null;
        }

        if (($peek['_validity'] ?? '') !== 'active') {
            $this->clearPendingClarification($conversation);

            return null;
        }

        unset($peek['_validity'], $peek['is_valid']);

        return $peek;
    }

    /**
     * Check if customer text contains grounded mention of a variant.
     */
    public function textMatchesVariant(string $text, MenuItemVariant $variant): bool
    {
        $vName = trim($variant->name);
        if ($vName === '') {
            return false;
        }

        // Exact case-insensitive boundary search
        // Matches e.g. "medium", "3 medium tikka", "medium wala", "medium krdo", "large chahiye", "small"
        $escaped = preg_quote($vName, '/');
        $pattern = '/(?:\b|_|^|[^a-zA-Z0-9])'.$escaped.'(?:\b|_|$|[^a-zA-Z0-9])/iu';

        if (preg_match($pattern, $text)) {
            return true;
        }

        // Support standard multi-word parts (e.g. "Family Pack" -> "family")
        if (str_contains($vName, ' ')) {
            $words = explode(' ', $vName);
            $allWordsMatch = true;
            foreach ($words as $w) {
                $w = trim($w);
                if (strlen($w) > 2) {
                    $wEscaped = preg_quote($w, '/');
                    if (! preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.$wEscaped.'(?:\b|_|$|[^a-zA-Z0-9])/iu', $text)) {
                        $allWordsMatch = false;
                        break;
                    }
                }
            }
            if ($allWordsMatch) {
                return true;
            }
        }

        // Check safe 1-letter alias if unambiguous for this variant among siblings
        $firstChar = mb_strtolower(mb_substr($vName, 0, 1));
        if (preg_match('/^[a-z]$/', $firstChar)) {
            $siblings = $variant->item?->variants ?? collect();
            if ($siblings->isNotEmpty()) {
                $sameFirst = $siblings->filter(fn ($sv) => mb_strtolower(mb_substr($sv->name, 0, 1)) === $firstChar);
                if ($sameFirst->count() === 1) {
                    // Safe alias
                    if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.$firstChar.'(?:\b|_|$|[^a-zA-Z0-9])/iu', $text)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Derive safe, unambiguous aliases for a set of variants.
     * Includes full lower-cased variant names, and unique 1-letter prefixes
     * only when strictly unambiguous across all configured variants.
     *
     * @param  Collection|array  $variants
     * @return array<string, MenuItemVariant>
     */
    public function deriveSafeAliases($variants): array
    {
        $aliases = [];
        $firstLetters = [];

        foreach ($variants as $v) {
            $name = mb_strtolower(trim($v->name));
            $aliases[$name] = $v;

            // First character alias (e.g. s, m, l, j)
            $firstChar = mb_substr($name, 0, 1);
            if (preg_match('/^[a-z]$/i', $firstChar)) {
                $firstLetters[$firstChar][] = $v;
            }
        }

        // Only register single-character alias if it maps to EXACTLY ONE variant
        foreach ($firstLetters as $char => $matchingVariants) {
            if (count($matchingVariants) === 1) {
                $aliases[$char] = $matchingVariants[0];
            }
        }

        return $aliases;
    }

    /**
     * Check if customer text mentions a specific add-on (by name or normalized words).
     *
     * @param  MenuItemAddOn|object  $addOn
     */
    public function textMentionsAddOn(string $text, $addOn): bool
    {
        $cleanText = mb_strtolower(trim($text));
        $addOnName = mb_strtolower(trim($addOn->name ?? ''));
        if (empty($addOnName) || empty($cleanText)) {
            return false;
        }

        // Direct full name substring match
        if (str_contains($cleanText, $addOnName)) {
            return true;
        }

        // Substring match without spaces
        $noSpacesAddon = str_replace(' ', '', $addOnName);
        $noSpacesText = str_replace(' ', '', $cleanText);
        if (str_contains($noSpacesText, $noSpacesAddon)) {
            return true;
        }

        // Individual significant words match (e.g. "dip sauce" matches "sauce" or "dip")
        $words = preg_split('/\s+/', $addOnName);
        foreach ($words as $w) {
            $w = trim($w);
            if (mb_strlen($w) >= 3 && preg_match('/\b'.preg_quote($w, '/').'\b/u', $cleanText)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve compound variant distribution (e.g. "1 l or 1 j", "1 large aur 1 jumbo", "medium")
     * against expected requested quantity.
     */
    public function resolveVariantDistribution(
        MenuItem $menuItem,
        ?string $customerText,
        int $requestedQuantity = 1,
        ?array $pendingClarification = null
    ): ?array {
        if ($customerText === null || trim($customerText) === '') {
            return null;
        }

        $variants = $menuItem->variants ?? collect();
        if ($variants->isEmpty()) {
            return null;
        }

        $aliases = $this->deriveSafeAliases($variants);
        $cleanText = mb_strtolower(trim($customerText));

        // 1. Number word mapping (English + Roman Urdu)
        $numMap = [
            '1' => 1, 'one' => 1, 'ek' => 1, 'ik' => 1,
            '2' => 2, 'two' => 2, 'do' => 2,
            '3' => 3, 'three' => 3, 'teen' => 3,
            '4' => 4, 'four' => 4, 'char' => 4, 'chaar' => 4,
            '5' => 5, 'five' => 5, 'paanch' => 5, 'panch' => 5,
            '6' => 6, 'six' => 6, 'che' => 6, 'chhe' => 6,
            '7' => 7, 'seven' => 7, 'saat' => 7,
            '8' => 8, 'eight' => 8, 'aath' => 8,
            '9' => 9, 'nine' => 9, 'nau' => 9,
            '10' => 10, 'ten' => 10, 'das' => 10,
        ];

        // 2. Check if we already have partial allocations from pending clarification
        $existingAllocations = [];
        if (is_array($pendingClarification) && ! empty($pendingClarification['partial_allocations'])) {
            foreach ($pendingClarification['partial_allocations'] as $pAlloc) {
                $v = $variants->firstWhere('id', $pAlloc['variant_id']);
                if ($v) {
                    $existingAllocations[] = [
                        'variant' => $v,
                        'variant_id' => (string) $v->id,
                        'variant_name' => $v->name,
                        'quantity' => (int) $pAlloc['quantity'],
                    ];
                }
            }
        }

        $existingQtySum = array_sum(array_column($existingAllocations, 'quantity'));
        $remainingExpected = max(0, $requestedQuantity - $existingQtySum);

        // 3. Parse customer tokens for quantities and variant aliases
        // E.g.: "1 l or 1 j", "1 large aur 1 jumbo", "1 l, 1 j", "large aur jumbo", "jumbo", "medium 2 krdo"
        $parsed = [];
        $hasExplicitVariantQuantity = false;
        $numKeys = implode('|', array_keys($numMap));
        $pattern = '/(?:^|[,\s\+\/])(?:('.$numKeys.')\s*)?([a-zA-Z]+)(?:\s*('.$numKeys.'))?(?=[,\s\+\/]|$)/u';

        preg_match_all($pattern, $cleanText, $matches, PREG_SET_ORDER);

        foreach ($matches as $m) {
            $rawQty = trim($m[1] ?? '');
            if ($rawQty === '' && ! empty($m[3])) {
                $rawQty = trim($m[3]);
            }
            $token = mb_strtolower(trim($m[2] ?? ''));

            if (isset($aliases[$token])) {
                $qty = 1;
                if (! empty($rawQty)) {
                    $hasExplicitVariantQuantity = true;
                    if (isset($numMap[$rawQty])) {
                        $qty = $numMap[$rawQty];
                    } elseif (is_numeric($rawQty)) {
                        $qty = (int) $rawQty;
                    }
                }

                $v = $aliases[$token];
                $vId = (string) $v->id;

                if (isset($parsed[$vId])) {
                    $parsed[$vId]['quantity'] += $qty;
                } else {
                    $parsed[$vId] = [
                        'variant' => $v,
                        'variant_id' => $vId,
                        'variant_name' => $v->name,
                        'quantity' => $qty,
                    ];
                }
            }
        }

        // If no variants parsed from token scan, return null
        if (empty($parsed)) {
            return null;
        }

        $newAllocations = array_values($parsed);

        // If customer only named 1 variant (e.g. "medium" or "m") without explicit quantity,
        // and there are NO other new allocations, and existingAllocations was empty:
        // The customer chose that single variant for the ENTIRE requested quantity!
        if (count($newAllocations) === 1 && empty($existingAllocations)) {
            $single = $newAllocations[0];
            if (! $hasExplicitVariantQuantity) {
                $single['quantity'] = $requestedQuantity;
                $newAllocations = [$single];
            }
        } elseif (count($newAllocations) === 1 && ! empty($existingAllocations)) {
            // Customer is providing the remaining variant selection (e.g. "jumbo")
            $single = $newAllocations[0];
            if (! $hasExplicitVariantQuantity) {
                $single['quantity'] = $remainingExpected;
                $newAllocations = [$single];
            }
        }

        // Merge existing partial allocations with new allocations
        $allAllocationsMap = [];
        foreach ($existingAllocations as $ea) {
            $allAllocationsMap[$ea['variant_id']] = $ea;
        }

        foreach ($newAllocations as $na) {
            if (isset($allAllocationsMap[$na['variant_id']])) {
                $allAllocationsMap[$na['variant_id']]['quantity'] += $na['quantity'];
            } else {
                $allAllocationsMap[$na['variant_id']] = $na;
            }
        }

        $combinedAllocations = array_values($allAllocationsMap);
        $totalAllocated = array_sum(array_column($combinedAllocations, 'quantity'));

        if ($totalAllocated === $requestedQuantity) {
            return [
                'status' => 'complete',
                'allocations' => $combinedAllocations,
                'total_quantity' => $totalAllocated,
            ];
        }

        if ($totalAllocated < $requestedQuantity) {
            $remaining = $requestedQuantity - $totalAllocated;
            $notedSummaries = array_map(fn ($a) => "{$a['quantity']} {$a['variant_name']}", $combinedAllocations);
            $notedStr = implode(', ', $notedSummaries);

            return [
                'status' => 'partial',
                'allocated' => $combinedAllocations,
                'allocated_quantity' => $totalAllocated,
                'remaining_quantity' => $remaining,
                'message' => "{$notedStr} note kar liya hai. Baqi {$remaining} {$menuItem->name} ke liye size/variant bata dein.",
            ];
        }

        // totalAllocated > $requestedQuantity
        return [
            'status' => 'exceeded',
            'allocated_quantity' => $totalAllocated,
            'requested_quantity' => $requestedQuantity,
            'message' => "Aap ne {$requestedQuantity} {$menuItem->name} mangwaye thay lekin {$totalAllocated} bataye hain. Barah-e-karam {$requestedQuantity} ke mutabiq size bata dein.",
        ];
    }

    /**
     * Store pending variant clarification requirement in conversation metadata.
     */
    public function storePendingVariantClarification(
        Conversation $conversation,
        MenuItem $menuItem,
        int $quantity,
        ?string $instructions = null,
        ?string $customerText = null,
        array $excludedSegments = []
    ): void {
        $variants = $menuItem->variants ?? collect();
        $options = $variants->map(fn ($v) => [
            'id' => (string) $v->id,
            'name' => $v->name,
            'price' => $v->price_override !== null ? (float) $v->price_override : (float) $menuItem->price,
        ])->values()->all();

        $metadata = $conversation->metadata ?? [];
        $previousPending = $metadata['pending_clarification'] ?? null;
        $previousPlan = $metadata['pending_order_plan'] ?? null;
        $createdAt = now()->toIso8601String();
        $optionNames = $variants->pluck('name')->implode(', ');
        $clarificationMessage = $menuItem->name !== ''
            ? "{$menuItem->name} ke liye size/variant select karein: {$optionNames}."
            : "Barah-e-karam size/variant select karein: {$optionNames}.";

        $metadata['pending_clarification'] = [
            'type' => 'variant_selection',
            'menu_item_id' => (string) $menuItem->id,
            'item_name' => (string) $menuItem->name,
            'quantity' => max($quantity, 1),
            'options' => $options,
            'message' => $clarificationMessage,
            'special_instructions' => $instructions,
            'created_at' => $createdAt,
        ];

        if ($customerText !== null) {
            $isAdvancingItemClarification = is_array($previousPending)
                && ($previousPending['type'] ?? null) === 'item_selection'
                && in_array((string) $menuItem->id, $previousPending['candidate_item_ids'] ?? [], true)
                && is_array($previousPlan)
                && ($previousPlan['parent_clarification_created_at'] ?? null) === ($previousPending['created_at'] ?? null);

            if ($isAdvancingItemClarification) {
                $plan = $previousPlan['intents'] ?? [];
                $plan[] = [
                    'menu_item_id' => (string) $menuItem->id,
                    'item_name' => (string) $menuItem->name,
                    'quantity' => max(1, $quantity),
                    'state' => 'awaiting_variant',
                    'requires_variant' => true,
                ];
                $metadata['pending_order_plan'] = [
                    'created_at' => $previousPlan['created_at'],
                    'intents' => $plan,
                ];
            } else {
                $plan = [];
                $parsedSegments = $this->parseMultiItemOrder($conversation->business_id, $customerText, $conversation, $excludedSegments)['segments'] ?? [];

                foreach ($parsedSegments as $segment) {
                    $status = $segment['status'] ?? null;
                    if ($status === 'ambiguous' && ! empty($segment['candidate_items'])) {
                        $candidateList = collect($segment['candidate_items'])->map(fn ($item) => [
                            'id' => (string) $item->id,
                            'name' => (string) $item->name,
                        ])->values()->all();

                        $plan[] = [
                            'item_name' => (string) ($segment['span'] ?? 'Item'),
                            'quantity' => max(1, (int) ($segment['quantity'] ?? 1)),
                            'state' => 'ambiguous',
                            'candidate_items' => $candidateList,
                        ];
                        continue;
                    }

                    $candidate = $segment['item'] ?? null;
                    if (! $candidate instanceof MenuItem || ! in_array($status, ['resolved', 'variant_required'], true)) {
                        continue;
                    }

                    $candidateQuantity = $segment['quantity'] ?? 1;
                    $plan[] = [
                        'menu_item_id' => (string) $candidate->id,
                        'item_name' => (string) $candidate->name,
                        'quantity' => max(1, (int) $candidateQuantity),
                        'state' => (string) $candidate->id === (string) $menuItem->id ? 'awaiting_variant' : 'pending',
                        'requires_variant' => $candidate->variants->filter(fn ($variant) => $variant->is_available !== false)->count() > 1,
                    ];
                }

                if (count($plan) > 1) {
                    $metadata['pending_order_plan'] = [
                        'created_at' => $createdAt,
                        'intents' => $plan,
                    ];
                }
            }
        }

        $conversation->metadata = $metadata;
        $conversation->save();

        Log::info('Stored pending variant clarification', [
            'conversation_id' => $conversation->id,
            'menu_item_id' => $menuItem->id,
            'quantity' => $quantity,
        ]);
    }

    /**
     * Update pending variant clarification with partial allocations.
     */
    public function updatePendingVariantPartialAllocations(
        Conversation $conversation,
        MenuItem $menuItem,
        int $requestedQuantity,
        array $partialAllocations,
        ?string $instructions = null
    ): void {
        $metadata = $conversation->metadata ?? [];
        $pending = $metadata['pending_clarification'] ?? [];

        $cleanAllocations = array_map(fn ($a) => [
            'variant_id' => (string) $a['variant_id'],
            'variant_name' => (string) $a['variant_name'],
            'quantity' => (int) $a['quantity'],
        ], $partialAllocations);

        $metadata['pending_clarification'] = array_merge($pending, [
            'type' => 'variant_selection',
            'menu_item_id' => (string) $menuItem->id,
            'item_name' => (string) $menuItem->name,
            'quantity' => $requestedQuantity,
            'partial_allocations' => $cleanAllocations,
            'special_instructions' => $instructions,
            'created_at' => now()->toIso8601String(),
        ]);

        $conversation->metadata = $metadata;
        $conversation->save();
    }

    /**
     * Clear pending clarification from conversation metadata.
     * Uses fresh DB state to prevent overwriting concurrently or recently committed metadata (e.g. committed_cart_batches).
     */
    public function clearPendingClarification(Conversation $conversation): void
    {
        $fresh = Conversation::where('id', $conversation->id)->first();
        if (! $fresh) {
            return;
        }

        $metadata = $fresh->metadata ?? [];
        if (isset($metadata['pending_clarification'])) {
            unset($metadata['pending_clarification']);
            $fresh->metadata = $metadata;
            $fresh->save();

            $conversation->metadata = $metadata;

            Log::info('Cleared pending clarification', [
                'conversation_id' => $conversation->id,
            ]);
        } else {
            $conversation->metadata = $metadata;
        }
    }

    /**
     * Store pending item clarification when customer request is ambiguous among multiple menu items.
     */
    public function storePendingItemClarification(
        Conversation $conversation,
        $candidateItems,
        int $quantity,
        array $parsedSegments = []
    ): void {
        $candidateList = collect($candidateItems)->map(fn ($item) => [
            'id' => (string) $item->id,
            'name' => (string) $item->name,
        ])->values()->all();

        $metadata = $conversation->metadata ?? [];
        $createdAt = now()->toIso8601String();
        $metadata['pending_clarification'] = [
            'type' => 'item_selection',
            'candidate_item_ids' => array_column($candidateList, 'id'),
            'candidate_item_names' => array_column($candidateList, 'name'),
            'candidates' => $candidateList,
            'quantity' => max(1, $quantity),
            'created_at' => $createdAt,
        ];

        $siblingIntents = [];
        foreach ($parsedSegments as $segment) {
            $item = $segment['item'] ?? null;
            if (! $item instanceof MenuItem || ! in_array($segment['status'] ?? null, ['resolved', 'variant_required'], true)) {
                continue;
            }

            $siblingIntents[] = [
                'menu_item_id' => (string) $item->id,
                'item_name' => (string) $item->name,
                'quantity' => max(1, (int) ($segment['quantity'] ?? 1)),
                'state' => ($segment['status'] ?? null) === 'variant_required' ? 'awaiting_variant' : 'pending',
                'requires_variant' => ($segment['status'] ?? null) === 'variant_required'
                    || $item->variants->filter(fn ($variant) => $variant->is_available !== false)->count() > 1,
            ];
        }

        if ($siblingIntents !== []) {
            $metadata['pending_order_plan'] = [
                'created_at' => $createdAt,
                'parent_clarification_created_at' => $createdAt,
                'intents' => $siblingIntents,
            ];
        }

        $conversation->metadata = $metadata;
        $conversation->save();

        Log::info('Stored pending item clarification', [
            'conversation_id' => $conversation->id,
            'candidate_count' => count($candidateList),
            'quantity' => $quantity,
        ]);
    }

    /**
     * Store explicit pending item proposal awaiting customer affirmation/rejection.
     */
    public function storePendingItemProposal(
        Conversation $conversation,
        MenuItem $menuItem,
        int $quantity = 1,
        ?string $variantId = null,
        ?string $sourceMessageId = null
    ): void {
        $metadata = $conversation->metadata ?? [];
        $variant = null;
        if ($variantId) {
            $variant = $menuItem->variants->firstWhere('id', $variantId);
        }
        $metadata['pending_clarification'] = [
            'type' => 'item_proposal',
            'menu_item_id' => (string) $menuItem->id,
            'item_name' => (string) $menuItem->name,
            'variant_id' => $variant ? (string) $variant->id : null,
            'variant_name' => $variant ? (string) $variant->name : null,
            'quantity' => max(1, $quantity),
            'source_message_id' => $sourceMessageId,
            'created_at' => now()->toIso8601String(),
        ];
        $conversation->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;
    }

    /**
     * Authoritatively resolve MenuItem against customer text or active pending clarification.
     * Prevents Gemini UUID from bypassing ambiguity when customer text is generic (e.g. "pizza").
     *
     * @return array{status: 'resolved'|'ambiguous', item?: MenuItem, quantity?: int, error?: string, candidate_items?: mixed, message?: string, source?: string}
     */
    public function resolveGroundedMenuItem(
        string $businessId,
        MenuItem|string|null $candidateItem,
        ?string $customerText,
        ?Conversation $conversation,
        int $proposedQuantity = 1,
        bool $isTrustedProgrammatic = false
    ): array {
        if (is_string($candidateItem) && ! empty($candidateItem)) {
            $candidateItem = MenuItem::where('business_id', $businessId)->find($candidateItem);
        }
        // 1. Programmatic invocation without customer text context
        if ($customerText === null) {
            if ($isTrustedProgrammatic && $candidateItem) {
                return [
                    'status' => 'resolved',
                    'item' => $candidateItem,
                    'quantity' => max(1, $proposedQuantity),
                    'source' => 'programmatic',
                ];
            }

            return [
                'status' => 'unmatched',
                'error' => 'CUSTOMER_GROUNDING_CONTEXT_REQUIRED',
                'message' => 'Customer text or explicit trusted programmatic context is required for transactional operations.',
            ];
        }

        $cleanText = mb_strtolower(trim($customerText));
        if ($cleanText === '') {
            return [
                'status' => 'unmatched',
                'error' => 'ITEM_GROUNDING_REQUIRED',
                'message' => 'No item request found in customer message.',
            ];
        }

        // 2. Active pending clarification for item or variant selection
        $pending = $conversation ? $this->peekPendingClarification($conversation) : null;
        if ($pending && in_array($pending['type'] ?? '', ['variant_selection', 'item_proposal'], true) && ($pending['_validity'] ?? '') === 'active') {
            $itemId = $pending['menu_item_id'] ?? null;
            if ($itemId && Str::isUuid($itemId)) {
                $pendingItem = MenuItem::where('business_id', $businessId)->where('id', $itemId)->where('is_available', true)->with(['variants', 'addOns'])->first();
                if ($pendingItem) {
                    // Check if customer text explicitly requests a DIFFERENT available menu item
                    $otherAvailableItems = MenuItem::where('business_id', $businessId)
                        ->where('id', '!=', $itemId)
                        ->where('is_available', true)
                        ->get();
                    $requestedDifferentItem = false;
                    foreach ($otherAvailableItems as $otherItem) {
                        $otherLower = mb_strtolower(trim($otherItem->name));
                        if (str_contains($cleanText, $otherLower)) {
                            $requestedDifferentItem = true;
                            break;
                        }
                        if (! empty($otherItem->aliases) && is_array($otherItem->aliases)) {
                            foreach ($otherItem->aliases as $alias) {
                                $aliasClean = mb_strtolower(trim($alias));
                                if ($aliasClean !== '' && preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($aliasClean, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                                    $requestedDifferentItem = true;
                                    break 2;
                                }
                            }
                        }
                        $otherWords = array_filter(preg_split('/\s+/', $otherLower), fn ($w) => mb_strlen(trim($w)) >= 3);
                        $pendingWords = array_filter(preg_split('/\s+/', mb_strtolower(trim($pendingItem->name))), fn ($w) => mb_strlen(trim($w)) >= 3);
                        $uniqueOtherWords = array_diff($otherWords, $pendingWords);
                        foreach ($uniqueOtherWords as $w) {
                            if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($w, '/').'s?(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                                $requestedDifferentItem = true;
                                break 2;
                            }
                        }
                    }

                    if (! $requestedDifferentItem) {
                        $preservedQty = (int) ($pending['quantity'] ?? 1);
                        $anchors = array_filter(array_merge([$pendingItem->name], $pendingItem->aliases ?? [], preg_split('/\s+/', mb_strtolower($pendingItem->name))));
                        $finalQty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, $preservedQty);

                        return [
                            'status' => 'resolved',
                            'item' => $pendingItem,
                            'quantity' => $finalQty,
                            'source' => 'pending_clarification',
                        ];
                    }
                }
            }
        }

        if ($pending && ($pending['type'] ?? '') === 'item_selection' && ($pending['_validity'] ?? '') === 'active') {
            $candidateIds = array_values(array_filter((array) ($pending['candidate_item_ids'] ?? []), fn ($id) => Str::isUuid($id)));
            $preservedQty = (int) ($pending['quantity'] ?? 1);
            $candidateItems = ! empty($candidateIds) ? MenuItem::where('business_id', $businessId)->whereIn('id', $candidateIds)->where('is_available', true)->with(['variants', 'addOns'])->get() : collect();

            $matchingCandidates = [];
            $exactCandidateMatches = [];
            foreach ($candidateItems as $item) {
                $itemNameLower = mb_strtolower(trim($item->name));
                if (str_contains($cleanText, $itemNameLower)) {
                    $exactCandidateMatches[] = $item;
                    $matchingCandidates[] = $item;

                    continue;
                }
                if (! empty($item->aliases) && is_array($item->aliases)) {
                    foreach ($item->aliases as $alias) {
                        $aliasClean = mb_strtolower(trim($alias));
                        if ($aliasClean !== '' && preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($aliasClean, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                            $matchingCandidates[] = $item;
                            break;
                        }
                    }
                    if (in_array($item, $matchingCandidates, true)) {
                        continue;
                    }
                }
                $otherNames = $candidateItems->where('id', '!=', $item->id)->pluck('name')->all();
                $uniqueTokens = $this->getUniqueTokensForEntity($item->name, $otherNames);
                foreach ($uniqueTokens as $tok) {
                    if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($tok, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                        $matchingCandidates[] = $item;
                        break;
                    }
                }
            }

            // A complete canonical name is stronger evidence than shared
            // tokens: "Chicken Tikka Pizza" must never remain ambiguous with
            // the shorter "Chicken Tikka" candidate.
            if (count($exactCandidateMatches) === 1) {
                $matchedItem = $exactCandidateMatches[0];
                $anchors = array_filter(array_merge([$matchedItem->name], $matchedItem->aliases ?? []));

                return [
                    'status' => 'resolved',
                    'item' => $matchedItem,
                    'quantity' => $this->extractGenericRequestQuantityFromText($customerText, $anchors, $preservedQty),
                    'source' => 'pending_exact_name',
                ];
            }

            if (count($matchingCandidates) === 1) {
                $matchedItem = $matchingCandidates[0];
                $anchors = array_filter(array_merge([$matchedItem->name], $matchedItem->aliases ?? [], $this->getUniqueTokensForEntity($matchedItem->name, [])));
                $finalQty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, $preservedQty);

                return [
                    'status' => 'resolved',
                    'item' => $matchedItem,
                    'quantity' => $finalQty,
                    'source' => 'pending_clarification',
                ];
            }

            if (count($matchingCandidates) > 1) {
                // Check if one candidate has unique distinguishing tokens present in text
                $distinguishedMatches = [];
                foreach ($matchingCandidates as $cand) {
                    $otherNames = collect($matchingCandidates)->where('id', '!=', $cand->id)->pluck('name')->all();
                    $uniqueTokens = $this->getUniqueTokensForEntity($cand->name, $otherNames);
                    foreach ($uniqueTokens as $tok) {
                        if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($tok, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                            $distinguishedMatches[] = $cand;
                            break;
                        }
                    }
                }

                if (count($distinguishedMatches) === 1) {
                    $matchedItem = $distinguishedMatches[0];
                    $anchors = array_filter(array_merge([$matchedItem->name], $matchedItem->aliases ?? [], $this->getUniqueTokensForEntity($matchedItem->name, [])));
                    $finalQty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, $preservedQty);

                    return [
                        'status' => 'resolved',
                        'item' => $matchedItem,
                        'quantity' => $finalQty,
                        'source' => 'pending_distinguished_token',
                    ];
                }

                return [
                    'status' => 'ambiguous',
                    'error' => 'ITEM_SELECTION_REQUIRED',
                    'candidate_items' => $matchingCandidates,
                    'quantity' => $preservedQty,
                    'message' => 'Multiple items match your choice ('.collect($matchingCandidates)->pluck('name')->implode(', ').'). Please specify which one.',
                ];
            }
        }

        // 3. Independent Resolution against all tenant available menu items
        $availableItems = MenuItem::where('business_id', $businessId)->where('is_available', true)->with(['variants', 'addOns'])->get();
        if ($availableItems->isEmpty()) {
            return [
                'status' => 'unmatched',
                'error' => 'ITEM_GROUNDING_REQUIRED',
                'message' => 'No available menu items found.',
            ];
        }

        // Try high-accuracy typo-tolerant & token-scored match first
        $scoredMatch = $this->matchPhraseToMenuItems($availableItems, $cleanText);
        if ($scoredMatch['status'] === 'resolved') {
            /** @var MenuItem $matchedItem */
            $matchedItem = $scoredMatch['item'];
            $anchors = array_filter(array_merge([$matchedItem->name], $matchedItem->aliases ?? []));
            $qty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

            return [
                'status' => 'resolved',
                'item' => $matchedItem,
                'quantity' => $qty,
                'source' => $scoredMatch['source'] ?? 'typo_token_match',
            ];
        }

        // Match items against customer text
        $matchingItems = [];
        $exactNameMatches = [];
        $aliasMatches = [];
        $matchedWordsMap = [];

        foreach ($availableItems as $item) {
            $nameLower = mb_strtolower(trim($item->name));
            if (str_contains($cleanText, $nameLower)) {
                $exactNameMatches[] = $item;
                $matchingItems[] = $item;

                continue;
            }

            // Check configured MenuItem::$aliases
            $hasAliasMatch = false;
            if (! empty($item->aliases) && is_array($item->aliases)) {
                foreach ($item->aliases as $alias) {
                    $aliasClean = mb_strtolower(trim($alias));
                    if ($aliasClean !== '' && preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($aliasClean, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                        $aliasMatches[] = $item;
                        $matchingItems[] = $item;
                        $hasAliasMatch = true;
                        break;
                    }
                }
            }
            if ($hasAliasMatch) {
                continue;
            }

            // Word-level matching (minimum length 3)
            $words = array_filter(preg_split('/\s+/', $nameLower), fn ($w) => mb_strlen(trim($w)) >= 3);
            foreach ($words as $w) {
                if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($w, '/').'s?(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                    $matchingItems[] = $item;
                    $matchedWordsMap[$w] = true;
                    break;
                }
            }
        }

        $matchingItems = array_values(array_unique($matchingItems, SORT_REGULAR));

        // If no direct item name/alias/word match was found, and a candidateItem was provided,
        // verify whether customer text references variants or add-ons of that candidate item:
        if (empty($matchingItems) && ! empty($candidateItem)) {
            $candidate = $availableItems->firstWhere('id', $candidateItem->id);
            if ($candidate) {
                $hasCandidateVariant = false;
                if ($candidate->variants) {
                    foreach ($candidate->variants as $variant) {
                        $vName = mb_strtolower(trim($variant->name));
                        if (mb_strlen($vName) >= 3 && preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($vName, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                            $hasCandidateVariant = true;
                            $matchedWordsMap[$vName] = true;
                            break;
                        }
                    }
                }
                $hasCandidateAddon = false;
                if ($candidate->addOns) {
                    foreach ($candidate->addOns as $addon) {
                        $aName = mb_strtolower(trim($addon->name));
                        if (mb_strlen($aName) >= 3 && preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($aName, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                            $hasCandidateAddon = true;
                            $matchedWordsMap[$aName] = true;
                            break;
                        }
                    }
                }
                if ($hasCandidateVariant || $hasCandidateAddon) {
                    $matchingItems[] = $candidate;
                }
            }
        }

        // Case A: 0 items matched
        if (empty($matchingItems)) {
            return [
                'status' => 'unmatched',
                'error' => 'ITEM_GROUNDING_REQUIRED',
                'message' => 'No menu item could be grounded from customer message. Please ask customer which item they would like.',
            ];
        }

        // Case B: Exactly 1 item matched
        if (count($matchingItems) === 1) {
            $matchedItem = $matchingItems[0];
            $anchors = array_filter(array_merge([$matchedItem->name], $matchedItem->aliases ?? [], array_keys($matchedWordsMap)));
            $qty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

            return [
                'status' => 'resolved',
                'item' => $matchedItem,
                'quantity' => $qty,
                'source' => ! empty($exactNameMatches) ? 'exact_name' : (! empty($aliasMatches) ? 'alias' : 'unique_token'),
            ];
        }

        // Case C: Multiple items matched
        // If there is an exact name match that uniquely resolves one item:
        if (count($exactNameMatches) === 1) {
            $matchedItem = $exactNameMatches[0];
            $anchors = array_filter(array_merge([$matchedItem->name], $matchedItem->aliases ?? []));
            $qty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

            return [
                'status' => 'resolved',
                'item' => $matchedItem,
                'quantity' => $qty,
                'source' => 'exact_name',
            ];
        }

        // If there is an alias match that uniquely resolves one item:
        if (count($aliasMatches) === 1 && empty($exactNameMatches)) {
            $cand = $aliasMatches[0];
            $otherMatches = collect($matchingItems)->where('id', '!=', $cand->id);
            $hasConflict = false;
            foreach ($cand->aliases ?? [] as $alias) {
                $aliasClean = mb_strtolower(trim($alias));
                if ($aliasClean !== '' && preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($aliasClean, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                    foreach ($otherMatches as $other) {
                        if (str_contains(mb_strtolower($other->name), $aliasClean)) {
                            $hasConflict = true;
                            break 2;
                        }
                    }
                }
            }

            if (! $hasConflict) {
                $matchedItem = $aliasMatches[0];
                $anchors = array_filter(array_merge([$matchedItem->name], $matchedItem->aliases ?? []));
                $qty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

                return [
                    'status' => 'resolved',
                    'item' => $matchedItem,
                    'quantity' => $qty,
                    'source' => 'alias',
                ];
            }
        }

        // Check if one item has unique distinguishing tokens present in text:
        $distinguishedMatches = [];
        foreach ($matchingItems as $item) {
            $otherNames = collect($matchingItems)->where('id', '!=', $item->id)->pluck('name')->all();
            $uniqueTokens = $this->getUniqueTokensForEntity($item->name, $otherNames);
            foreach ($uniqueTokens as $tok) {
                if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($tok, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                    $distinguishedMatches[] = $item;
                    break;
                }
            }
        }

        if (count($distinguishedMatches) === 1) {
            $matchedItem = $distinguishedMatches[0];
            $anchors = array_filter(array_merge([$matchedItem->name], $matchedItem->aliases ?? [], array_keys($matchedWordsMap)));
            $qty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

            return [
                'status' => 'resolved',
                'item' => $matchedItem,
                'quantity' => $qty,
                'source' => 'unique_token',
            ];
        }

        // Ambiguous among multiple items!
        $anchors = array_merge(array_keys($matchedWordsMap), collect($matchingItems)->pluck('name')->all());
        $extractedQty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

        if ($conversation) {
            $this->storePendingItemClarification($conversation, $matchingItems, $extractedQty);
        }

        return [
            'status' => 'ambiguous',
            'error' => 'ITEM_SELECTION_REQUIRED',
            'candidate_items' => $matchingItems,
            'quantity' => $extractedQty,
            'message' => 'Hamaray paas multiple items dastiyab hain ('.collect($matchingItems)->pluck('name')->implode(', ').'). Barah-e-karam batayein konsa item chahiye?',
        ];
    }

    /**
     * Store pending deal clarification when customer request is ambiguous among multiple deals.
     */
    public function storePendingDealClarification(
        Conversation $conversation,
        $candidateDeals,
        int $quantity
    ): void {
        $candidateList = collect($candidateDeals)->map(fn ($deal) => [
            'id' => (string) $deal->id,
            'name' => (string) $deal->name,
        ])->values()->all();

        $metadata = $conversation->metadata ?? [];
        $metadata['pending_clarification'] = [
            'type' => 'deal_selection',
            'candidate_deal_ids' => array_column($candidateList, 'id'),
            'candidate_deal_names' => array_column($candidateList, 'name'),
            'candidates' => $candidateList,
            'quantity' => max(1, $quantity),
            'deal_quantity' => max(1, $quantity),
            'created_at' => now()->toIso8601String(),
        ];

        $conversation->metadata = $metadata;
        $conversation->save();

        Log::info('Stored pending deal clarification', [
            'conversation_id' => $conversation->id,
            'candidate_count' => count($candidateList),
            'quantity' => $quantity,
        ]);
    }

    /**
     * Store pending deal option clarification when a bundled deal item requires variant selection.
     */
    public function storePendingDealOptionClarification(
        Conversation $conversation,
        MenuDeal $deal,
        MenuItem $menuItem,
        int $quantity,
        array $resolvedSelections = [],
        array $remainingMenuItemIds = []
    ): void {
        $variants = $menuItem->variants ?? collect();
        $options = $variants->map(fn ($v) => [
            'variant_id' => (string) $v->id,
            'name' => $v->name,
        ])->values()->all();

        $metadata = $conversation->metadata ?? [];
        $metadata['pending_clarification'] = [
            'type' => 'deal_option_selection',
            'deal_id' => (string) $deal->id,
            'deal_name' => (string) $deal->name,
            'deal_quantity' => max(1, $quantity),
            'quantity' => max(1, $quantity),
            'menu_item_id' => (string) $menuItem->id,
            'pending_menu_item_id' => (string) $menuItem->id,
            'pending_item_name' => (string) $menuItem->name,
            'remaining_menu_item_ids' => array_values(array_map('strval', $remainingMenuItemIds)),
            'resolved_selections' => $resolvedSelections,
            'available_choices' => $options,
            'created_at' => now()->toIso8601String(),
        ];

        $conversation->metadata = $metadata;
        $conversation->save();

        Log::info('Stored pending deal option clarification', [
            'conversation_id' => $conversation->id,
            'deal_id' => $deal->id,
            'item_id' => $menuItem->id,
            'quantity' => $quantity,
            'resolved_count' => count($resolvedSelections),
            'remaining_count' => count($remainingMenuItemIds),
        ]);
    }

    /**
     * Authoritatively resolve MenuDeal against customer text or active pending clarification.
     * Prevents Gemini UUID from bypassing ambiguity when multiple active deals exist.
     *
     * @return array{status: 'resolved'|'ambiguous'|'unmatched', deal?: MenuDeal, quantity?: int, error?: string, candidate_deals?: mixed, message?: string, source?: string}
     */
    public function resolveGroundedDeal(
        string $businessId,
        ?MenuDeal $candidateDeal,
        ?string $customerText,
        ?Conversation $conversation,
        int $proposedQuantity = 1,
        bool $isTrustedProgrammatic = false
    ): array {
        if ($customerText === null) {
            if ($isTrustedProgrammatic && $candidateDeal) {
                return [
                    'status' => 'resolved',
                    'deal' => $candidateDeal,
                    'quantity' => max(1, $proposedQuantity),
                    'source' => 'programmatic',
                ];
            }

            return [
                'status' => 'unmatched',
                'error' => 'CUSTOMER_GROUNDING_CONTEXT_REQUIRED',
                'message' => 'Customer text or explicit trusted programmatic context is required for transactional operations.',
            ];
        }

        $cleanText = mb_strtolower(trim($customerText));
        if ($cleanText === '') {
            return [
                'status' => 'unmatched',
                'error' => 'DEAL_GROUNDING_REQUIRED',
                'message' => 'No deal request found in customer message.',
            ];
        }

        // 1. Check active pending clarification for deal option or deal selection
        $pending = $conversation ? $this->peekPendingClarification($conversation) : null;
        if ($pending && ($pending['type'] ?? '') === 'deal_option_selection' && ($pending['_validity'] ?? '') === 'active') {
            $dealId = $pending['deal_id'] ?? null;
            if ($dealId && Str::isUuid($dealId)) {
                $pendingDeal = MenuDeal::where('business_id', $businessId)->where('id', $dealId)->where('is_available', true)->with(['items.menuItem.variants'])->first();
                if ($pendingDeal) {
                    $preservedQty = (int) ($pending['quantity'] ?? $pending['deal_quantity'] ?? 1);
                    $anchors = array_filter(array_merge([$pendingDeal->name], $pendingDeal->ai_aliases ?? [], preg_split('/\s+/', mb_strtolower($pendingDeal->name)), ['deal', 'deals']));
                    $finalQty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, $preservedQty);

                    return [
                        'status' => 'resolved',
                        'deal' => $pendingDeal,
                        'quantity' => $finalQty,
                        'source' => 'pending_deal_option',
                    ];
                }
            }
        }

        if ($pending && ($pending['type'] ?? '') === 'deal_selection' && ($pending['_validity'] ?? '') === 'active') {
            $candidateIds = array_values(array_filter((array) ($pending['candidate_deal_ids'] ?? []), fn ($id) => Str::isUuid($id)));
            $preservedQty = (int) ($pending['quantity'] ?? 1);
            $candidateDeals = ! empty($candidateIds) ? MenuDeal::where('business_id', $businessId)->whereIn('id', $candidateIds)->where('is_available', true)->with(['items.menuItem.variants'])->get() : collect();

            $matchingDeals = [];
            foreach ($candidateDeals as $deal) {
                $nameLower = mb_strtolower(trim($deal->name));
                if (str_contains($cleanText, $nameLower)) {
                    $matchingDeals[] = $deal;

                    continue;
                }
                if (! empty($deal->ai_aliases) && is_array($deal->ai_aliases)) {
                    foreach ($deal->ai_aliases as $alias) {
                        $aliasClean = mb_strtolower(trim($alias));
                        if ($aliasClean !== '' && preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($aliasClean, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                            $matchingDeals[] = $deal;
                            break;
                        }
                    }
                    if (in_array($deal, $matchingDeals, true)) {
                        continue;
                    }
                }
                $otherNames = $candidateDeals->where('id', '!=', $deal->id)->pluck('name')->all();
                $uniqueTokens = $this->getUniqueTokensForEntity($deal->name, $otherNames);
                foreach ($uniqueTokens as $tok) {
                    if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($tok, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                        $matchingDeals[] = $deal;
                        break;
                    }
                }
            }

            if (count($matchingDeals) === 1) {
                $matchedDeal = $matchingDeals[0];
                $anchors = array_filter(array_merge([$matchedDeal->name], $matchedDeal->ai_aliases ?? [], ['deal', 'deals']));
                $finalQty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, $preservedQty);

                if ($conversation) {
                    $this->clearPendingClarification($conversation);
                }

                return [
                    'status' => 'resolved',
                    'deal' => $matchedDeal,
                    'quantity' => $finalQty,
                    'source' => 'pending_clarification',
                ];
            }

            if (count($matchingDeals) > 1) {
                return [
                    'status' => 'ambiguous',
                    'error' => 'DEAL_SELECTION_REQUIRED',
                    'candidate_deals' => $matchingDeals,
                    'quantity' => $preservedQty,
                    'message' => 'Multiple deals match your choice ('.collect($matchingDeals)->pluck('name')->implode(', ').'). Please specify which deal you prefer.',
                ];
            }
        }

        // 2. Independent Resolution against all tenant active deals
        $activeDeals = MenuDeal::where('business_id', $businessId)->where('is_available', true)->with(['items.menuItem.variants'])->get();
        if ($activeDeals->isEmpty()) {
            return [
                'status' => 'unmatched',
                'error' => 'DEAL_GROUNDING_REQUIRED',
                'message' => 'No active deals found.',
            ];
        }

        $specificMatches = [];
        $aliasMatches = [];
        foreach ($activeDeals as $deal) {
            $nameLower = mb_strtolower(trim($deal->name));
            if (str_contains($cleanText, $nameLower)) {
                $specificMatches[] = $deal;

                continue;
            }

            if (! empty($deal->ai_aliases) && is_array($deal->ai_aliases)) {
                foreach ($deal->ai_aliases as $alias) {
                    $aliasClean = mb_strtolower(trim($alias));
                    if ($aliasClean !== '' && preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($aliasClean, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                        $specificMatches[] = $deal;
                        $aliasMatches[] = $deal;
                        break;
                    }
                }
            }
        }

        $specificMatches = array_values(array_unique($specificMatches, SORT_REGULAR));

        if (count($specificMatches) === 1) {
            $matchedDeal = $specificMatches[0];
            $anchors = array_filter(array_merge([$matchedDeal->name], $matchedDeal->ai_aliases ?? [], ['deal', 'deals']));
            $qty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

            return [
                'status' => 'resolved',
                'deal' => $matchedDeal,
                'quantity' => $qty,
                'source' => ! empty($aliasMatches) ? 'alias' : 'exact_deal_name',
            ];
        }

        if (count($specificMatches) > 1) {
            $anchors = array_filter(array_merge(collect($specificMatches)->pluck('name')->all(), ['deal', 'deals']));
            $extractedQty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

            if ($conversation) {
                $this->storePendingDealClarification($conversation, $specificMatches, $extractedQty);
            }

            return [
                'status' => 'ambiguous',
                'error' => 'DEAL_SELECTION_REQUIRED',
                'candidate_deals' => $specificMatches,
                'quantity' => $extractedQty,
                'message' => 'Hamaray paas multiple deals dastiyab hain ('.collect($specificMatches)->pluck('name')->implode(', ').'). Barah-e-karam batayein konsi deal chahiye?',
            ];
        }

        // If no specific match, check generic word "deal" or "deals"
        $hasGenericDealWord = preg_match('/\b(deals?|combo|package|bundle)\b/iu', $cleanText);
        if ($hasGenericDealWord) {
            if ($activeDeals->count() === 1) {
                // Exactly 1 active deal in business -> uniquely maps to this deal!
                $matchedDeal = $activeDeals[0];
                $anchors = array_filter(array_merge([$matchedDeal->name], $matchedDeal->ai_aliases ?? [], ['deal', 'deals']));
                $qty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

                return [
                    'status' => 'resolved',
                    'deal' => $matchedDeal,
                    'quantity' => $qty,
                    'source' => 'sole_active_deal',
                ];
            }

            // Multiple active deals exist
            $anchors = array_filter(array_merge(collect($activeDeals)->pluck('name')->all(), ['deal', 'deals']));
            $extractedQty = $this->extractGenericRequestQuantityFromText($customerText, $anchors, null);

            if ($conversation) {
                $this->storePendingDealClarification($conversation, $activeDeals, $extractedQty);
            }

            return [
                'status' => 'ambiguous',
                'error' => 'DEAL_SELECTION_REQUIRED',
                'candidate_deals' => $activeDeals,
                'quantity' => $extractedQty,
                'message' => 'Hamaray paas multiple deals dastiyab hain ('.collect($activeDeals)->pluck('name')->implode(', ').'). Barah-e-karam batayein konsi deal chahiye?',
            ];
        }

        // Unmatched
        return [
            'status' => 'unmatched',
            'error' => 'DEAL_GROUNDING_REQUIRED',
            'message' => 'No deal could be grounded from customer message. Please ask customer which deal they would like.',
        ];
    }

    /**
     * Filter add-ons to only include those grounded in customer text.
     * Prevents AI from hallucinating unrequested upsells.
     * Enforces unique-choice identity: shared generic tokens cannot authorize a choice between siblings.
     */
    public function filterGroundedAddOns(MenuItem $menuItem, array $addOnsInput, ?string $customerText): array
    {
        if (empty($addOnsInput)) {
            return [];
        }

        // Programmatic / direct tool invocation without customer text context
        if ($customerText === null) {
            return $addOnsInput;
        }

        if (trim($customerText) === '') {
            return [];
        }

        $grounded = [];
        $cleanText = mb_strtolower($customerText);
        $allAddOns = $menuItem->addOns ?? collect();

        foreach ($addOnsInput as $addOn) {
            $name = is_array($addOn) ? ($addOn['name'] ?? '') : (string) $addOn;
            $name = trim($name);
            if ($name === '') {
                continue;
            }

            // Match against menuItem addOns
            $matchedAddOn = $allAddOns->firstWhere('name', $name)
                ?? $allAddOns->first(fn ($a) => mb_strtolower($a->name) === mb_strtolower($name))
                ?? $allAddOns->first(fn ($a) => (string) $a->id === (string) $name);

            $checkName = $matchedAddOn ? $matchedAddOn->name : $name;
            $escaped = preg_quote(mb_strtolower($checkName), '/');

            // 1. Exact canonical name match
            if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.$escaped.'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                $grounded[] = $addOn;

                continue;
            }

            // 2. Unique distinguishing token among sibling add-ons
            $siblingNames = $allAddOns->filter(fn ($a) => (string) $a->id !== (string) ($matchedAddOn?->id ?? ''))->pluck('name')->all();
            $uniqueTokens = $this->getUniqueTokensForEntity($checkName, $siblingNames);

            $matchedUnique = false;
            foreach ($uniqueTokens as $tok) {
                if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($tok, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                    $matchedUnique = true;
                    break;
                }
            }

            if ($matchedUnique) {
                $grounded[] = $addOn;
            }
        }

        return $grounded;
    }

    /**
     * Check if customer text contains grounded evidence for a payment method.
     */
    /**
     * Check if customer text contains grounded evidence for a payment method.
     * Enforces newest-first override, active cart journey scoping, and negation awareness.
     */
    public function isPaymentMethodGrounded(string $paymentMethod, ?string $customerText, ?Conversation $conversation = null): bool
    {
        // Programmatic / direct tool invocation without customer text context and no conversation
        if ($customerText === null && $conversation === null) {
            return true;
        }

        $canonical = \App\Domain\Restaurant\Services\PaymentMethodResolver::resolve($paymentMethod)
            ?? mb_strtolower(trim($paymentMethod));

        // Collect candidate customer messages in reverse chronological order (newest first).
        $turns = [];
        if (! empty($customerText)) {
            $turns[] = trim($customerText);
        }

        if ($conversation !== null) {
            $msgQuery = Message::where('conversation_id', $conversation->id)
                ->where('direction', 'inbound')
                ->whereIn('sender_type', ['customer', 'client'])
                ->latest('created_at');

            // Scope to active cart journey or messages created after the latest order
            $activeCart = Cart::where('conversation_id', $conversation->id)
                ->whereIn('status', ['active', 'open'])
                ->latest()
                ->first();

            if ($activeCart && $activeCart->created_at) {
                $msgQuery->where('created_at', '>=', $activeCart->created_at->subMinutes(5));
            } else {
                $latestOrder = \App\Models\RestaurantOrder::where('conversation_id', $conversation->id)
                    ->latest()
                    ->first();
                if ($latestOrder && $latestOrder->created_at) {
                    $msgQuery->where('created_at', '>', $latestOrder->created_at);
                } else {
                    $msgQuery->where('created_at', '>=', now()->subHours(2));
                }
            }

            $inboundTexts = $msgQuery->take(15)->pluck('content')->filter()->toArray();
            foreach ($inboundTexts as $inboundText) {
                $clean = trim((string) $inboundText);
                if (empty($turns) || mb_strtolower($turns[0]) !== mb_strtolower($clean)) {
                    $turns[] = $clean;
                }
            }
        }

        if (empty($turns)) {
            return false;
        }

        // Evaluate turns from NEWEST to OLDEST.
        // The newest explicit customer statement regarding payment determines the choice.
        foreach ($turns as $turnText) {
            $lower = mb_strtolower(str_replace('_', ' ', $turnText));

            // 1. Explicit negation check for this target method (e.g. "cod nahi", "jazzcash not")
            if ($this->isPaymentMethodExplicitlyNegated($canonical, $lower)) {
                return false;
            }

            // 2. Explicit selection check for this target method
            $targetSelected = $this->matchesPaymentMethodSelection($canonical, $lower);

            // 3. Check if an alternative payment method was explicitly chosen in this turn
            $competingSelected = $this->getCompetingPaymentMethodSelection($canonical, $lower);

            if ($targetSelected && ! $competingSelected) {
                return true;
            }

            if ($targetSelected && $competingSelected) {
                // Both mentioned: verify target is not negated while competing is
                return true;
            }

            if ($competingSelected && ! $targetSelected) {
                // Customer explicitly chose a different payment method in this newer turn; overrides older choices
                return false;
            }
        }

        return false;
    }

    /**
     * Check if a payment method is explicitly negated in text.
     */
    private function isPaymentMethodExplicitlyNegated(string $method, string $text): bool
    {
        $patterns = match ($method) {
            'cod' => [
                '/\b(?:nahi|nhi|mat|no|not|cancel|don\'?t)\s+(?:chahiye\s+|hoga\s+|karna\s+|se\s+)?(cod|cash|cash\s+on\s+delivery)\b/iu',
                '/\b(cod|cash|cash\s+on\s+delivery)\b\s*(?:bhi\s*)?(?:nahi|nhi|mat\s+karna|cancel|not|no|na\s+karna)\b/iu',
            ],
            'jazzcash' => [
                '/\b(?:nahi|nhi|mat|no|not|cancel|don\'?t)\s+(?:chahiye\s+|hoga\s+|karna\s+|se\s+)?(jazzcash|jazz\s*cash)\b/iu',
                '/\b(jazzcash|jazz\s*cash)\b\s*(?:bhi\s*)?(?:nahi|nhi|mat\s+karna|cancel|not|no|na\s+karna)\b/iu',
            ],
            'easypaisa' => [
                '/\b(?:nahi|nhi|mat|no|not|cancel|don\'?t)\s+(?:chahiye\s+|hoga\s+|karna\s+|se\s+)?(easypaisa|easy\s*paisa|esypsa)\b/iu',
                '/\b(easypaisa|easy\s*paisa|esypsa)\b\s*(?:bhi\s*)?(?:nahi|nhi|mat\s+karna|cancel|not|no|na\s+karna)\b/iu',
            ],
            'bank_transfer' => [
                '/\b(?:nahi|nhi|mat|no|not|cancel|don\'?t)\s+(?:chahiye\s+|hoga\s+|karna\s+|se\s+)?(bank|transfer|bank\s*transfer|online\s*transfer|account)\b/iu',
                '/\b(bank|transfer|bank\s*transfer|online\s*transfer|account)\b\s*(?:bhi\s*)?(?:nahi|nhi|mat\s+karna|cancel|not|no|na\s+karna)\b/iu',
            ],
            'card' => [
                '/\b(?:nahi|nhi|mat|no|not|cancel|don\'?t)\s+(?:chahiye\s+|hoga\s+|karna\s+|se\s+)?(card|credit\s*card|debit\s*card|visa|mastercard)\b/iu',
                '/\b(card|credit\s*card|debit\s*card|visa|mastercard)\b\s*(?:se\s+|bhi\s*)?(?:nahi|nhi|mat\s+karna|cancel|not|no|na\s+karna|mat)\b/iu',
            ],
            default => [],
        };

        foreach ($patterns as $pattern) {
            if ($pattern && preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if text explicitly selects the target payment method.
     */
    private function matchesPaymentMethodSelection(string $method, string $text): bool
    {
        return match ($method) {
            'cod' => (bool) (
                preg_match('/\b(cash\s+on\s+delivery|cod|cash\s+pe|cash\s+dunga|delivery\s+pe\s+cash|delivery\s+par\s+cash|cash\s+payment|cash\s+hoga)\b/iu', $text)
                || preg_match('/\b(?:pay|payment|karenga|karunga|dunga|through|via|by|pe|par|se)\s+cash\b/iu', $text)
                || preg_match('/\bcash\s+(?:karengy|karenge|krnga|dena\s+hai|se\s+dunga|se\s+payment)\b/iu', $text)
                || preg_match('/(?:^|[^\w])cash(?:$|[^\w])/iu', $text)
            ),
            'jazzcash' => (bool) preg_match('/\b(jazzcash|jazz\s*cash)\b/iu', $text),
            'easypaisa' => (bool) preg_match('/\b(easypaisa|easy\s*paisa|esypsa)\b/iu', $text),
            'bank_transfer' => $this->matchesBankTransferSelection($text),
            'card' => (bool) (
                preg_match('/\b(credit\s*card|debit\s*card|card\s+payment|card\s+se|card\s+pe|card\s+machine|pos\s+machine|visa|mastercard)\b/iu', $text)
                || preg_match('/\b(?:pay|payment|through|via|by|pe|par|se)\s+card\b/iu', $text)
            ),
            default => str_contains($text, $method),
        };
    }

    /**
     * Check if text matches bank transfer payment without false positives from address landmarks.
     */
    private function matchesBankTransferSelection(string $text): bool
    {
        // Ignore location landmarks like "near bank", "bank road", "bank ke samne", "meezan bank ke paas"
        $isLandmark = preg_match('/(?:near|opposite|ke\s+samne|ke\s+paas|wali\s+gali|road|chowk|stop|branch)\s+(?:meezan|hbl|ubl|mcb|bank)/iu', $text)
            || preg_match('/(?:meezan|hbl|ubl|mcb|bank)\s+(?:road|chowk|stop|branch|ke\s+samne|ke\s+paas)/iu', $text);

        if ($isLandmark) {
            // Only match if explicit payment words exist in addition to landmark
            return (bool) preg_match('/\b(bank\s+transfer|online\s+transfer|direct\s+transfer|ibft)\b/iu', $text);
        }

        return (bool) (
            preg_match('/\b(bank\s+transfer|online\s+transfer|direct\s+transfer|bank\s+account|ibft|iban|account\s+transfer)\b/iu', $text)
            || preg_match('/\b(?:via|through|by|pe|par|se)\s*(?:bank|meezan|hbl|ubl|mcb|bank\s+alfalah)\b/iu', $text)
            || preg_match('/\b(?:meezan|hbl|ubl|mcb|bank\s+alfalah)\s*(?:transfer|se|pe|account|payment)\b/iu', $text)
        );
    }

    /**
     * Check if a competing supported payment method is explicitly chosen in text.
     */
    private function getCompetingPaymentMethodSelection(string $targetMethod, string $text): ?string
    {
        $allMethods = ['cod', 'jazzcash', 'easypaisa', 'bank_transfer', 'card'];
        foreach ($allMethods as $method) {
            if ($method === $targetMethod) {
                continue;
            }
            if ($this->matchesPaymentMethodSelection($method, $text) && ! $this->isPaymentMethodExplicitlyNegated($method, $text)) {
                return $method;
            }
        }

        return null;
    }

    public function storePendingPaymentSelection(Conversation $conversation, array $availableMethods): void
    {
        $metadata = $conversation->metadata ?? [];
        $metadata['pending_clarification'] = [
            'type' => 'payment_selection',
            'available_payment_methods' => array_values(array_map(
                fn (array $method) => $method['code'] ?? null,
                $availableMethods
            )),
            'created_at' => now()->toIso8601String(),
        ];

        $conversation->metadata = $metadata;
        $conversation->save();
    }

    /**
     * Get enabled fulfillment types for the business.
     *
     * @return array<int, string>
     */
    public function getEnabledFulfillmentTypes(Business $business): array
    {
        $metadata = $business->metadata ?? [];

        if (isset($metadata['fulfillment_types']) && is_array($metadata['fulfillment_types'])) {
            $filtered = array_values(array_filter($metadata['fulfillment_types'], fn ($t) => in_array($t, ['delivery', 'pickup'], true)));
            if (! empty($filtered)) {
                return $filtered;
            }
        }

        $types = [];

        // Check delivery availability: enabled unless explicitly false and has delivery pricing/zones
        $deliveryExplicit = $metadata['delivery_enabled'] ?? null;
        $deliveryFeeConfigured = isset($metadata['delivery_fee']) && $metadata['delivery_fee'] !== null && $metadata['delivery_fee'] !== '';
        $deliveryZonesConfigured = ! empty($metadata['delivery_zones']);

        $deliveryAllowed = $deliveryExplicit !== false && ($deliveryExplicit === true || $deliveryFeeConfigured || $deliveryZonesConfigured);
        if ($deliveryAllowed) {
            $types[] = 'delivery';
        }

        // Check pickup availability: enabled when explicitly configured true
        $pickupExplicit = $metadata['pickup_enabled'] ?? null;
        $pickupAllowed = $pickupExplicit === true;
        if ($pickupAllowed) {
            $types[] = 'pickup';
        }

        return ! empty($types) ? $types : ['delivery'];
    }

    /**
     * Resolve whether a valid fulfillment choice is grounded in customer input or conversation state.
     *
     * @return array{fulfillment_type: string, source: string}|null
     */
    public function resolveGroundedFulfillment(
        ?string $customerText,
        ?Conversation $conversation,
        Business $business,
        ?string $attemptedFulfillment = null
    ): ?array {
        $enabledTypes = $this->getEnabledFulfillmentTypes($business);

        // 1. If only one fulfillment type is enabled, allow that sole choice without ambiguity
        if (count($enabledTypes) === 1) {
            return [
                'fulfillment_type' => $enabledTypes[0],
                'source' => 'sole_configured_type',
            ];
        }

        // 2. Programmatic / direct tool invocation without customer text context
        if ($customerText === null) {
            if (! empty($attemptedFulfillment) && in_array($attemptedFulfillment, $enabledTypes, true)) {
                return [
                    'fulfillment_type' => $attemptedFulfillment,
                    'source' => 'programmatic',
                ];
            }

            return null;
        }

        $cleanText = trim($customerText);

        // 3. Check direct evidence in incoming customer text
        if ($cleanText !== '') {
            $groundedFromText = $this->extractFulfillmentFromText($cleanText);
            if ($groundedFromText && in_array($groundedFromText, $enabledTypes, true)) {
                if ($conversation) {
                    $this->storeFulfillmentChoice($conversation, $groundedFromText);
                }

                return [
                    'fulfillment_type' => $groundedFromText,
                    'source' => 'customer_text',
                ];
            }
        }

        // 4. Check conversation metadata for previously grounded fulfillment selection
        if ($conversation) {
            $savedFulfillment = $conversation->metadata['fulfillment_type'] ?? null;
            if (! empty($savedFulfillment) && in_array($savedFulfillment, $enabledTypes, true)) {
                return [
                    'fulfillment_type' => $savedFulfillment,
                    'source' => 'conversation_state',
                ];
            }
        }

        // 5. Fall back to attempted fulfillment if valid and provided
        if (! empty($attemptedFulfillment) && in_array($attemptedFulfillment, $enabledTypes, true)) {
            if ($conversation) {
                $this->storeFulfillmentChoice($conversation, $attemptedFulfillment);
            }

            return [
                'fulfillment_type' => $attemptedFulfillment,
                'source' => 'attempted_fulfillment',
            ];
        }

        return null;
    }

    /**
     * Extract fulfillment type from customer text tokens.
     */
    public function extractFulfillmentFromText(string $text): ?string
    {
        $lower = mb_strtolower(trim($text));

        // Delivery tokens
        if (preg_match('/\b(delivery|deliver|ghar|home\s*delivery|bhej\s*(do|dein|dijiye|na)?|rider|mangwana|mangwa\s*do|deliver\s*(kar|karo|krdo|kr\s*do|karna))\b/iu', $lower)) {
            return 'delivery';
        }

        // Pickup / Takeaway tokens
        if (preg_match('/\b(pickup|pick\s*up|takeaway|take\s*away|parcel|khud\s*(a\s*kar|le\s*lunga|le\s*jaunga|collect)|counter|dokan\s*se|restaurant\s*se)\b/iu', $lower)) {
            return 'pickup';
        }

        return null;
    }

    /**
     * Persist customer fulfillment choice in conversation metadata.
     */
    public function storeFulfillmentChoice(Conversation $conversation, string $fulfillmentType): void
    {
        $metadata = $conversation->metadata ?? [];
        $metadata['fulfillment_type'] = $fulfillmentType;
        $conversation->metadata = $metadata;
        $conversation->save();
    }

    /**
     * Clear customer fulfillment choice from conversation metadata.
     */
    public function clearFulfillmentChoice(Conversation $conversation): void
    {
        $metadata = $conversation->metadata ?? [];
        if (isset($metadata['fulfillment_type'])) {
            unset($metadata['fulfillment_type']);
            $conversation->metadata = $metadata;
            $conversation->save();
        }
    }

    /**
     * Check if the conversation has already been greeted by AI in the current cycle.
     */
    public function isAlreadyGreeted(Conversation $conversation): bool
    {
        $metadata = $conversation->metadata ?? [];
        $greetedAt = $metadata['greeted_at'] ?? null;
        $sessionStartedAt = $metadata['ai_session_started_at'] ?? null;
        $idleHours = (int) config('ai.conversation_idle_hours', 24);

        if (! empty($greetedAt)) {
            try {
                $time = Carbon::parse($greetedAt);
                if (! empty($sessionStartedAt)) {
                    $sessionStart = Carbon::parse($sessionStartedAt);
                    if ($time->gte($sessionStart)) {
                        return true;
                    }
                } else {
                    if ($time->isAfter(now()->subHours($idleHours))) {
                        return true;
                    }
                }
            } catch (\Throwable) {
                // Invalid timestamp fallback to false
            }
        }

        // Fallback: Check if an outbound assistant message with genuine greeting content exists in active session
        $since = ! empty($sessionStartedAt)
            ? Carbon::parse($sessionStartedAt)
            : now()->subHours($idleHours);

        return Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->whereIn('sender_type', ['assistant', 'ai'])
            ->where('created_at', '>=', $since)
            ->where(function ($q) {
                $q->where('content', 'like', '%assalam%')
                    ->orWhere('content', 'like', '%welcome%')
                    ->orWhere('content', 'like', '%hello%')
                    ->orWhere('content', 'like', '%marhaba%')
                    ->orWhere('content', 'like', '%greetings%');
            })
            ->exists();
    }

    /**
     * Record that the first genuine AI greeting has occurred.
     */
    public function recordGreeting(Conversation $conversation): void
    {
        $fresh = Conversation::find($conversation->id);
        if (! $fresh) {
            return;
        }

        $metadata = $fresh->metadata ?? [];
        $metadata['greeted_at'] = now()->toIso8601String();
        $fresh->metadata = $metadata;
        $fresh->save();

        $conversation->metadata = $metadata;
    }

    public const WORD_NUMBER_MAP = [
        '1' => 1, 'one' => 1, 'ek' => 1, 'ik' => 1, 'aik' => 1,
        '2' => 2, 'two' => 2, 'do' => 2,
        '3' => 3, 'three' => 3, 'teen' => 3, 'tin' => 3,
        '4' => 4, 'four' => 4, 'char' => 4, 'chaar' => 4,
        '5' => 5, 'five' => 5, 'paanch' => 5, 'panch' => 5,
        '6' => 6, 'six' => 6, 'che' => 6, 'chhe' => 6, 'chhey' => 6,
        '7' => 7, 'seven' => 7, 'saat' => 7, 'sat' => 7,
        '8' => 8, 'eight' => 8, 'aath' => 8, 'ath' => 8,
        '9' => 9, 'nine' => 9, 'nau' => 9,
        '10' => 10, 'ten' => 10, 'das' => 10, 'dus' => 10,
    ];

    /**
     * Ensure the bot cites actual customer text for a destructive cart change.
     * The bot interprets intent; this only verifies that its cited span exists.
     */
    public function hasCustomerTextEvidence(?string $customerText, ?string $evidence): bool
    {
        if ($customerText === null || $evidence === null || trim($evidence) === '') {
            return false;
        }

        return mb_stripos($customerText, trim($evidence)) !== false;
    }

    /**
     * Derive unique distinguishing tokens for an entity among a list of sibling candidate names.
     * Excludes tokens shared with any sibling, as well as generic category words.
     *
     * @return array<int, string>
     */
    public function getUniqueTokensForEntity(string $targetName, array $siblingNames = []): array
    {
        $targetWords = array_filter(
            preg_split('/\s+/', mb_strtolower(trim($targetName))),
            fn ($w) => mb_strlen(trim($w)) >= 3
        );

        $siblingWords = [];
        foreach ($siblingNames as $sName) {
            $sWords = preg_split('/\s+/', mb_strtolower(trim($sName)));
            foreach ($sWords as $sw) {
                $sw = trim($sw);
                if (mb_strlen($sw) >= 3) {
                    $siblingWords[$sw] = true;
                }
            }
        }

        $genericTokens = [
            'mayo', 'dip', 'sauce', 'cheese', 'drink', 'pizza', 'burger', 'roll',
            'karahi', 'handi', 'deal', 'bottle', 'can', 'pack', 'piece', 'pcs',
            'extra', 'fresh', 'item', 'chutney',
        ];
        $genericMap = array_flip($genericTokens);

        $uniqueTokens = [];
        foreach ($targetWords as $w) {
            // Exclude words that appear in ANY sibling name
            if (isset($siblingWords[$w])) {
                continue;
            }
            // If siblings exist, also exclude pure generic category tokens
            if (! empty($siblingNames) && isset($genericMap[$w])) {
                continue;
            }
            $uniqueTokens[] = $w;
        }

        return array_values(array_unique($uniqueTokens));
    }

    /**
     * Extract grounded numeric quantity from customer text for a specific target item/add-on/deal.
     * Enforces entity-bound quantity: exact phrase first, then unique tokens among siblings.
     * Shared tokens between siblings cannot act as quantity anchors.
     */
    public function extractGroundedQuantityFromText(?string $text, ?string $targetName = null, array $siblingNames = []): ?int
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $clean = mb_strtolower(trim($text));
        $numKeys = implode('|', array_keys(self::WORD_NUMBER_MAP));

        if (! empty($targetName)) {
            $target = mb_strtolower(trim($targetName));
            $escaped = preg_quote($target, '/');

            // Tier 1: Exact canonical / full phrase match (highest precision)
            // Pattern 1a: Quantity BEFORE exact target phrase, e.g. "2 spicy mayo dip", "2x spicy mayo dip", "do garlic mayo dip", "ek aur zinger", "1 more zinger"
            if (preg_match('/(?:^|[^\w])(\d+|'.$numKeys.')\s*(?:x\s*|(?:aur|or|more|extra)\s+)?'.$escaped.'(?:$|[^\w])/iu', $clean, $m)) {
                $raw = trim($m[1]);

                return isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;
            }

            // Pattern 1b: Quantity AFTER exact target phrase, e.g. "spicy mayo dip 2", "garlic mayo dip 1"
            if (preg_match('/(?:^|[^\w])'.$escaped.'\s*(?:x\s*)?(\d+|'.$numKeys.')(?:$|[^\w])/iu', $clean, $m)) {
                $raw = trim($m[1]);

                return isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;
            }

            // Tier 2: Unique distinguishing token (only tokens that do NOT appear in any sibling entity)
            $uniqueTokens = $this->getUniqueTokensForEntity($targetName, $siblingNames);
            if (! empty($uniqueTokens)) {
                $targetPatterns = '(?:'.implode('|', array_map(fn ($w) => preg_quote($w, '/'), $uniqueTokens)).')';

                // Pattern 2a: Quantity BEFORE unique token, e.g. "2 spicy", "1 garlic", "ek aur zinger"
                if (preg_match('/(?:^|[^\w])(\d+|'.$numKeys.')\s*(?:x\s*|(?:aur|or|more|extra)\s+)?'.$targetPatterns.'(?:$|[^\w])/iu', $clean, $m)) {
                    $raw = trim($m[1]);

                    return isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;
                }

                // Pattern 2b: Quantity AFTER unique token, e.g. "spicy 2", "garlic 1"
                if (preg_match('/(?:^|[^\w])'.$targetPatterns.'\s*(?:x\s*)?(\d+|'.$numKeys.')(?:$|[^\w])/iu', $clean, $m)) {
                    $raw = trim($m[1]);

                    return isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;
                }
            }
        }

        return null;
    }

    /**
     * Inspect customer text for compound variant distributions (e.g. "1 large aur 1 jumbo", "1 l or 1 j").
     * Returns the sum of explicitly stated variant quantities, or null if no explicit variant quantities found.
     */
    public function getExplicitVariantTotalFromText(MenuItem $menuItem, ?string $customerText): ?int
    {
        if ($customerText === null || trim($customerText) === '') {
            return null;
        }

        $variants = $menuItem->variants ?? collect();
        if ($variants->isEmpty()) {
            return null;
        }

        $aliases = [];
        foreach ($variants as $v) {
            $vName = mb_strtolower(trim($v->name));
            $aliases[$vName] = $v;

            if (preg_match('/^(small|regular|medium|large|jumbo|xl|xxl|family|party|half|full|quarter|mini)/iu', $vName, $m)) {
                $short = mb_strtolower($m[1]);
                $aliases[$short] = $v;
                if (in_array($short, ['small', 'regular', 'medium', 'large', 'jumbo', 'family', 'party'])) {
                    $aliases[mb_substr($short, 0, 1)] = $v;
                }
            }
        }

        $cleanText = mb_strtolower(trim($customerText));
        $numMap = self::WORD_NUMBER_MAP;
        $numKeys = implode('|', array_keys($numMap));
        $pattern = '/(?:^|[,\s\+\/])(?:('.$numKeys.')\s*)?([a-zA-Z]+)(?:\s*('.$numKeys.'))?(?=[,\s\+\/]|$)/u';

        preg_match_all($pattern, $cleanText, $matches, PREG_SET_ORDER);

        $parsed = [];
        $explicitQuantitiesFound = false;

        foreach ($matches as $m) {
            $rawQty = trim($m[1] ?? '');
            if ($rawQty === '' && ! empty($m[3])) {
                $rawQty = trim($m[3]);
            }
            $token = mb_strtolower(trim($m[2] ?? ''));

            if (isset($aliases[$token])) {
                $qty = 1;
                if (! empty($rawQty)) {
                    $explicitQuantitiesFound = true;
                    if (isset($numMap[$rawQty])) {
                        $qty = $numMap[$rawQty];
                    } elseif (is_numeric($rawQty)) {
                        $qty = (int) $rawQty;
                    }
                }

                $vId = (string) $aliases[$token]->id;
                $parsed[$vId] = ($parsed[$vId] ?? 0) + $qty;
            }
        }

        // If at least one variant had explicit numeric quantity OR multiple variants were specified (e.g. "large aur jumbo")
        if (! empty($parsed) && ($explicitQuantitiesFound || count($parsed) > 1)) {
            $sum = array_sum($parsed);

            return $sum > 0 ? $sum : null;
        }

        return null;
    }

    /**
     * Extract standalone quantity from customer text when focused on a quantity update or single action.
     * E.g. "isko 3 krdo", "3 krdo", "3 kar do", "3 chahiye", "teen", "3"
     */
    public function extractStandaloneQuantityFromText(?string $text): ?int
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $clean = mb_strtolower(trim($text));
        $numKeys = implode('|', array_keys(self::WORD_NUMBER_MAP));

        // Pattern 1: Pure number string, e.g. "3", "teen"
        if (preg_match('/^(\d+|'.$numKeys.')$/iu', $clean, $m)) {
            $raw = trim($m[1]);

            return isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;
        }

        // Pattern 2: Explicit quantity update/demand verb, e.g. "isko 3 krdo", "3 krdo", "3 kar do", "3 chahiye", "do kaha tha"
        if (preg_match('/(?:^|[^\w])(\d+|'.$numKeys.')\s*(?:krdo|kar\s*do|karo|chahiye|mangwana|piece|adad|dafa|bhejo|pack|kaha\s*(?:tha)?|kahatha|bola\s*(?:tha)?|bolatha|mangwaya\s*(?:tha)?)(?:$|[^\w])/iu', $clean, $m)) {
            $raw = trim($m[1]);

            return isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;
        }

        return null;
    }

    /**
     * Extract grounded numeric quantity from customer text using generic dynamic anchors.
     * Works for ANY catalog vocabulary (wraps, platters, bowls, drinks, sandwiches, biryani, deals, etc.).
     * Never uses LLM proposedQuantity as evidence during customer turns.
     *
     * @param  array  $anchorPhrases  Phrases/words that can act as quantity anchors (e.g. entity name, aliases, matched words)
     * @param  int|null  $preservedQuantity  Active grounded pending quantity to retain if no explicit quantity in text
     */
    public function extractGenericRequestQuantityFromText(?string $text, array $anchorPhrases = [], ?int $preservedQuantity = null): int
    {
        if ($text === null || trim($text) === '') {
            return $preservedQuantity ?? 1;
        }

        $clean = mb_strtolower(trim($text));
        $numKeys = implode('|', array_keys(self::WORD_NUMBER_MAP));

        // 1. Check anchor phrases in text
        if (! empty($anchorPhrases)) {
            $filtered = array_filter(array_unique(array_map('trim', $anchorPhrases)), fn ($p) => mb_strlen($p) >= 2);
            usort($filtered, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

            foreach ($filtered as $phrase) {
                $phraseClean = mb_strtolower($phrase);
                $escaped = preg_quote($phraseClean, '/');

                // Pattern A: Leading quantity before anchor (e.g. "2 wraps", "2x wrap", "do deal", "2 pizza", "2 tikka", "ek aur zinger", "1 more zinger")
                if (preg_match('/(?:^|[^\w])(\d+|'.$numKeys.')\s*(?:x\s*|(?:aur|or|more|extra)\s+)?'.$escaped.'s?(?:$|[^\w])/iu', $clean, $m)) {
                    $raw = trim($m[1]);

                    return isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;
                }

                // Pattern B: Trailing quantity after anchor (e.g. "wraps 2", "deal 2", "pizza 2")
                if (preg_match('/(?:^|[^\w])'.$escaped.'s?\s*(?:x\s*)?(\d+|'.$numKeys.')(?:$|[^\w])/iu', $clean, $m)) {
                    $raw = trim($m[1]);

                    return isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;
                }
            }
        }

        // 2. Standalone quantity demand in text, e.g. "isko 3 krdo", "3 krdo", "3 chahiye", pure number "3"
        $standalone = $this->extractStandaloneQuantityFromText($clean);
        if ($standalone !== null && $standalone > 0) {
            return $standalone;
        }

        // 3. Retain active preserved pending quantity if customer didn't specify a new one
        if ($preservedQuantity !== null && $preservedQuantity > 0) {
            return $preservedQuantity;
        }

        // 4. Safe singular default
        return 1;
    }

    /**
     * Check if customer text contains grounded mention of an add-on.
     */
    public function textMatchesAddon(string $text, string $addonName, array $siblingNames = []): bool
    {
        $clean = mb_strtolower(trim($text));
        $aLower = mb_strtolower(trim($addonName));

        // 1. Exact full name match
        if (str_contains($clean, $aLower)) {
            return true;
        }

        // 2. Unique tokens among siblings (excluding shared words like "mayo", "dip", "sauce")
        $uniqueTokens = $this->getUniqueTokensForEntity($addonName, $siblingNames);
        if (! empty($uniqueTokens)) {
            foreach ($uniqueTokens as $tok) {
                if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($tok, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $clean)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve grounded quantity for an item being added to cart.
     * LLM numeric arguments are UNTRUSTED intent.
     * Enforces authority precedence:
     * current explicit customer correction > active grounded pending quantity > safe singular default where allowed
     */
    public function resolveGroundedItemQuantity(
        ?string $customerText,
        string $itemName,
        int $proposedQuantity = 1,
        bool $isNewAdd = true,
        ?int $preservedQuantity = null,
        array $aliases = []
    ): int {
        if ($customerText === null) {
            return $preservedQuantity ?? max(1, $proposedQuantity);
        }

        $clean = trim($customerText);
        if ($clean === '') {
            return $preservedQuantity ?? 1;
        }

        // 1. Current explicit customer correction in customer text (highest authority!)
        $groundedQty = $this->extractGroundedQuantityFromText($clean, $itemName);
        if ($groundedQty !== null && $groundedQty > 0) {
            return $groundedQty;
        }

        foreach ($aliases as $alias) {
            $aliasQty = $this->extractGroundedQuantityFromText($clean, (string) $alias);
            if ($aliasQty !== null && $aliasQty > 0) {
                return $aliasQty;
            }
        }

        $standaloneQty = $this->extractStandaloneQuantityFromText($clean);
        if ($standaloneQty !== null && $standaloneQty > 0) {
            return $standaloneQty;
        }

        // 2. Authoritative active pending clarification quantity (e.g. preserved from "3 tikka pizza")
        if ($preservedQuantity !== null && $preservedQuantity > 0) {
            return $preservedQuantity;
        }

        // 3. Safe singular default where allowed (never accept Gemini quantity > 1 without customer evidence!)
        return 1;
    }

    /**
     * Resolve grounded quantity for an add-on.
     */
    public function resolveGroundedAddonQuantity(
        ?string $customerText,
        string $addonName,
        ?int $proposedQuantity = null,
        bool $isNewAdd = true,
        array $siblingNames = []
    ): int {
        if ($customerText === null) {
            return max(1, $proposedQuantity ?? 1);
        }

        $clean = trim($customerText);
        if ($clean === '') {
            return 1;
        }

        $groundedQty = $this->extractGroundedQuantityFromText($clean, $addonName, $siblingNames);
        if ($groundedQty !== null && $groundedQty > 0) {
            return $groundedQty;
        }

        // If customer mentions add-on without explicit quantity, default is 1.
        // Never accept proposed quantity > 1 without evidence!
        return 1;
    }

    /**
     * Resolve grounded quantity for an item quantity update.
     */
    public function resolveGroundedUpdateQuantity(
        ?string $customerText,
        ?string $itemName,
        int $proposedQuantity,
        int $currentQuantity,
        ?string $removalEvidence = null
    ): int {
        if ($customerText === null) {
            return max(0, $proposedQuantity);
        }

        $clean = trim($customerText);
        if ($clean === '') {
            return $currentQuantity;
        }

        if ($proposedQuantity === 0) {
            if (! $this->hasCustomerTextEvidence($clean, $removalEvidence)) {
                throw new \InvalidArgumentException('CUSTOMER_REMOVAL_EVIDENCE_REQUIRED: Cite the exact customer text authorizing removal.');
            }

            return 0;
        }

        $lowerClean = mb_strtolower($clean);
        $numKeys = implode('|', array_keys(self::WORD_NUMBER_MAP));

        // 1. Explicit target total quantity (e.g. "total 3 kar do", "total 3", "quantity 3 kar do", "karke 3 kar do", "make it 3")
        // Highest priority: overrides articles or previous counts like "Ek Zinger Burger ki quantity... total 3 kar do"
        if (preg_match('/(?:total|karke|bana\s*do|bana\s*k|set\s*to|make\s*it|change\s*to)\s*(?:quantity\s*)?(\d+|'.$numKeys.')/iu', $lowerClean, $m)) {
            $raw = trim($m[1]);
            $target = isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;

            return max(0, $target);
        }

        if (preg_match('/(?:total\s*quantity|quantity)\s*(?:ko\s*|to\s*|karke\s*)?(\d+|'.$numKeys.')/iu', $lowerClean, $m)) {
            $raw = trim($m[1]);
            $target = isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;

            return max(0, $target);
        }

        if (preg_match('/(\d+|'.$numKeys.')\s*(?:total|kar\s*do|kardo|karo|bana\s*do|kaha\s*(?:tha)?|kahatha|bola\s*(?:tha)?|bolatha|mangwaya\s*(?:tha)?|likha\s*(?:tha)?)\b/iu', $lowerClean, $m)) {
            $raw = trim($m[1]);
            $target = isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;

            return max(0, $target);
        }

        // 2. Relative delta updates (e.g. "ek aur add kar do", "1 barha do", "ek kam kar do")
        if (preg_match('/(?:^|[^\w])(\d+|'.$numKeys.')\s*(?:aur\s*)?(?:barha|barhao|bada|badhao|add|extra|plus)\b/iu', $lowerClean, $m)) {
            $raw = trim($m[1]);
            $delta = isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;

            return max(0, $currentQuantity + $delta);
        }

        if (preg_match('/(?:^|[^\w])(\d+|'.$numKeys.')\s*(?:kam|ghata|minus|reduce|subtract)\b/iu', $lowerClean, $m)) {
            $raw = trim($m[1]);
            $delta = isset(self::WORD_NUMBER_MAP[$raw]) ? self::WORD_NUMBER_MAP[$raw] : (int) $raw;

            return max(0, $currentQuantity - $delta);
        }

        // 3. Standalone quantity demand (e.g. "3 krdo", "teen chahiye", "3")
        $standaloneQty = $this->extractStandaloneQuantityFromText($clean);
        if ($standaloneQty !== null) {
            return max(0, $standaloneQty);
        }

        // 4. Grounded quantity anchored to item name (e.g. "2 Zinger Burger")
        $groundedQty = $this->extractGroundedQuantityFromText($clean, $itemName);
        if ($groundedQty !== null) {
            return max(0, $groundedQty);
        }

        // 5. If proposed quantity has text evidence of the exact number (digit or word form)
        $wordNumsForProposed = array_keys(array_filter(self::WORD_NUMBER_MAP, fn ($v) => $v === $proposedQuantity));
        $wordNumPattern = implode('|', array_map('preg_quote', $wordNumsForProposed));
        if ($proposedQuantity > 0 && ! empty($wordNumPattern) && preg_match('/\b(?:'.$wordNumPattern.')\b/iu', $clean)) {
            return $proposedQuantity;
        }

        // Customer text provided no quantity update evidence; reject arbitrary change
        throw new \InvalidArgumentException("QUANTITY_GROUNDING_REQUIRED: Cannot update quantity to {$proposedQuantity} without customer-grounded quantity evidence in message: '{$clean}'.");
    }

    /**
     * Resolve grounded quantity for a combo deal being added to cart.
     */
    public function resolveGroundedDealQuantity(
        ?string $customerText,
        string $dealName,
        int $proposedQuantity = 1
    ): int {
        if ($customerText === null) {
            return max(1, $proposedQuantity);
        }

        $clean = trim($customerText);
        if ($clean === '') {
            return 1;
        }

        $groundedQty = $this->extractGroundedQuantityFromText($clean, $dealName);
        if ($groundedQty !== null && $groundedQty > 0) {
            return $groundedQty;
        }

        $standaloneQty = $this->extractStandaloneQuantityFromText($clean);
        if ($standaloneQty !== null && $standaloneQty > 0) {
            return $standaloneQty;
        }

        return 1;
    }

    /**
     * Expand common Roman Urdu and English transliterations/typos.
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
     * Calculate fuzzy similarity score between two tokens.
     */
    public function calculateTokenMatchScore(string $queryToken, string $targetToken): float
    {
        $q = mb_strtolower(trim($queryToken));
        $t = mb_strtolower(trim($targetToken));

        if ($q === '' || $t === '') {
            return 0.0;
        }

        if ($q === $t) {
            return 1.0;
        }

        // Check common transliterations
        $qExpanded = $this->expandTypoVariations($q);
        if (in_array($t, $qExpanded, true)) {
            return 0.95;
        }

        $tExpanded = $this->expandTypoVariations($t);
        if (in_array($q, $tExpanded, true)) {
            return 0.95;
        }

        // Edit distance checks
        $qLen = mb_strlen($q);
        $tLen = mb_strlen($t);
        $maxLen = max($qLen, $tLen);

        if ($maxLen >= 4 && levenshtein($q, $t) <= 1) {
            return 0.90;
        }

        if ($maxLen >= 6 && levenshtein($q, $t) <= 2) {
            similar_text($q, $t, $pct);
            if ($pct >= 70.0) {
                return 0.80;
            }
        }

        return 0.0;
    }

    /**
     * Match a search phrase to a collection of menu items or deals with typo tolerance and token scoring.
     *
     * @return array{status: string, item?: mixed, candidate_items?: array, score?: float, source?: string}
     */
    public function matchPhraseToMenuItems(iterable $items, string $phrase, bool $isExhaustive = false): array
    {
        $cleanPhrase = mb_strtolower(trim($phrase));
        if ($cleanPhrase === '') {
            return ['status' => 'unmatched'];
        }

        // Strip action words and noise
        $stopWords = [
            'krdo', 'kardo', 'kr do', 'kar do', 'kijiye', 'karein', 'chahiye', 'mangwa do', 'bhej do', 'pack krdo',
            'add krdo', 'add kardo', 'add', 'more', 'karo', 'dedo', 'de do', 'bhi', 'aur', 'or', 'and', 'plz', 'please', 'bhai', 'yar', 'yaar',
            'sath', 'mein', 'me', 'ke', 'wala', 'wali', 'wale', 'ek', 'do', 'teen', 'char', 'paanch', 'one',
            'two', 'three', 'four', 'five', 'with', 'extra', 'pieces', 'piece', 'pcs', 'krod',
            'logo k liye', 'logon k liye', 'logo ke liye', 'logon ke liye', 'ke liye', 'k liye', 'liye', 'logo', 'logon',
            'bandon k liye', 'bande', 'bandon', 'banday', 'person', 'persons', 'people',
        ];

        $filteredPhrase = $cleanPhrase;
        foreach ($stopWords as $sw) {
            $filteredPhrase = (string) preg_replace('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($sw, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', ' ', $filteredPhrase);
        }
        $filteredPhrase = trim((string) preg_replace('/\s+/', ' ', $filteredPhrase));

        $queryTokens = array_filter(preg_split('/\s+/', $filteredPhrase), fn ($w) => mb_strlen(trim($w)) >= 2);
        if (empty($queryTokens)) {
            $queryTokens = array_filter(preg_split('/\s+/', $cleanPhrase), fn ($w) => mb_strlen(trim($w)) >= 2);
        }

        if (empty($queryTokens)) {
            return ['status' => 'unmatched'];
        }

        // A restaurant-configured alias is direct catalog evidence. A unique
        // full-phrase alias must not lose to another item's fuzzy token score.
        $catalogPhrase = trim((string) preg_replace('/^\d+\s+/u', '', $filteredPhrase));
        $exactAliasItems = [];
        foreach ($items as $item) {
            foreach ($item->aliases ?? ($item->ai_aliases ?? []) as $alias) {
                $alias = mb_strtolower(trim((string) $alias));
                if ($alias !== '' && ($alias === $cleanPhrase || $alias === $filteredPhrase || $alias === $catalogPhrase)) {
                    $exactAliasItems[(string) $item->id] = $item;
                }
            }
        }
        if (count($exactAliasItems) === 1) {
            $aliasItem = reset($exactAliasItems);
            $catalogNameConflicts = [];
            foreach ($items as $otherItem) {
                if ((string) $otherItem->id !== (string) $aliasItem->id
                    && $catalogPhrase !== ''
                    && mb_stripos((string) $otherItem->name, $catalogPhrase) !== false) {
                    $catalogNameConflicts[] = $otherItem;
                }
            }
            if ($catalogNameConflicts === []) {
                return ['status' => 'resolved', 'item' => $aliasItem, 'source' => 'exact_alias'];
            }
            return ['status' => 'ambiguous', 'candidate_items' => array_merge([$aliasItem], $catalogNameConflicts)];
        }

        $scoredCandidates = [];

        foreach ($items as $item) {
            $itemName = mb_strtolower(trim($item->name));
            $itemTokens = array_filter(preg_split('/\s+/', $itemName), fn ($w) => mb_strlen(trim($w)) >= 2);
            $itemAliases = array_map(fn ($a) => mb_strtolower(trim($a)), $item->aliases ?? ($item->ai_aliases ?? []));

            // 1. Exact full name match or phrase contained in item name
            $isExactName = $cleanPhrase === $itemName || $filteredPhrase === $itemName;
            $isPhraseInName = (count($queryTokens) >= 2 && (str_contains($itemName, $cleanPhrase) || str_contains($itemName, $filteredPhrase)));
            $isNameInPhrase = (str_contains($cleanPhrase, $itemName) || str_contains($filteredPhrase, $itemName));

            if ($isExactName) {
                $scoredCandidates[] = [
                    'item' => $item,
                    'score' => 100.0,
                    'queryCoverage' => 1.0,
                    'matchedTokens' => count($itemTokens),
                    'matchType' => 'exact_name',
                ];

                continue;
            }

            if ($isPhraseInName) {
                // Customer phrase is fully contained in item name (e.g. "zinger burger" in "Double Zinger Burger")
                $itemCoverage = min(1.0, count($queryTokens) / max(1, count($itemTokens)));
                $scoredCandidates[] = [
                    'item' => $item,
                    'score' => 95.0 + ($itemCoverage * 5.0),
                    'queryCoverage' => 1.0,
                    'matchedTokens' => count($queryTokens),
                    'matchType' => 'phrase_in_name',
                ];

                continue;
            }

            if ($isNameInPhrase) {
                // Item name is contained in customer phrase (e.g. "Chicken Tikka" in "3 chicken tikka pizza")
                // Only grant full match if the query tokens are covered (ratio >= 0.99)
                $coverage = min(1.0, count($itemTokens) / max(1, count($queryTokens)));
                if ($coverage >= 0.99) {
                    $scoredCandidates[] = [
                        'item' => $item,
                        'score' => 98.0,
                        'queryCoverage' => 1.0,
                        'matchedTokens' => count($itemTokens),
                        'matchType' => 'exact_name',
                    ];

                    continue;
                }
                // Partial coverage: let token matching calculate its true score.
            }

            // 2. Exact or high-confidence alias match
            $matchedAlias = false;
            foreach ($itemAliases as $alias) {
                if ($alias === '') {
                    continue;
                }
                $isExactAlias = $cleanPhrase === $alias || $filteredPhrase === $alias;
                $isPhraseInAlias = (count($queryTokens) >= 2 && (str_contains($alias, $cleanPhrase) || str_contains($alias, $filteredPhrase)));
                $isAliasInPhrase = (str_contains($cleanPhrase, $alias) || str_contains($filteredPhrase, $alias));

                if ($isExactAlias) {
                    $scoredCandidates[] = [
                        'item' => $item,
                        'score' => 95.0,
                        'queryCoverage' => 1.0,
                        'matchedTokens' => count($itemTokens),
                        'matchType' => 'alias',
                    ];
                    $matchedAlias = true;
                    break;
                }

                if ($isPhraseInAlias) {
                    $scoredCandidates[] = [
                        'item' => $item,
                        'score' => 92.0,
                        'queryCoverage' => 1.0,
                        'matchedTokens' => count($queryTokens),
                        'matchType' => 'alias',
                    ];
                    $matchedAlias = true;
                    break;
                }

                if ($isAliasInPhrase) {
                    // Alias is contained in phrase (e.g. alias "fries" in "cheesy fries")
                    $aliasTokens = array_filter(preg_split('/\s+/', $alias), fn ($w) => mb_strlen(trim($w)) >= 2);
                    $coverage = min(1.0, count($aliasTokens) / max(1, count($queryTokens)));
                    if ($coverage >= 0.99) {
                        $scoredCandidates[] = [
                            'item' => $item,
                            'score' => 90.0,
                            'queryCoverage' => 1.0,
                            'matchedTokens' => count($itemTokens),
                            'matchType' => 'alias',
                        ];
                        $matchedAlias = true;
                        break;
                    }
                    // Partial alias match falls through to token-level matching below!
                }

                if ((mb_strlen($cleanPhrase) >= 4 && levenshtein($cleanPhrase, $alias) <= 1)
                    || (mb_strlen($filteredPhrase) >= 4 && levenshtein($filteredPhrase, $alias) <= 1)) {
                    $scoredCandidates[] = [
                        'item' => $item,
                        'score' => 90.0,
                        'queryCoverage' => 1.0,
                        'matchedTokens' => count($itemTokens),
                        'matchType' => 'alias',
                    ];
                    $matchedAlias = true;
                    break;
                }
            }
            if ($matchedAlias) {
                continue;
            }

            // 3. Token-level matching
            $matchedQueryTokens = 0;
            $totalTokenScore = 0.0;

            foreach ($queryTokens as $qTok) {
                $bestTokScore = 0.0;
                foreach ($itemTokens as $iTok) {
                    $score = $this->calculateTokenMatchScore($qTok, $iTok);
                    if ($score > $bestTokScore) {
                        $bestTokScore = $score;
                    }
                }
                foreach ($itemAliases as $alias) {
                    $aliasWords = array_filter(preg_split('/\s+/', $alias), fn ($w) => mb_strlen(trim($w)) >= 2);
                    foreach ($aliasWords as $aTok) {
                        $score = $this->calculateTokenMatchScore($qTok, $aTok);
                        if ($score > $bestTokScore) {
                            $bestTokScore = $score;
                        }
                    }
                }

                if ($bestTokScore >= 0.75) {
                    $matchedQueryTokens++;
                    $totalTokenScore += $bestTokScore;
                }
            }

            if ($matchedQueryTokens === 0) {
                continue;
            }

            $queryCoverage = $matchedQueryTokens / count($queryTokens);
            $itemCoverage = min(1.0, $matchedQueryTokens / max(1, count($itemTokens)));

            $compositeScore = ($queryCoverage * 60.0) + ($itemCoverage * 25.0) + ($totalTokenScore * 10.0);

            // Variant keyword matching boost
            if ($item->relationLoaded('variants') || isset($item->variants)) {
                foreach ($item->variants as $variant) {
                    if ($variant->is_available === false) {
                        continue;
                    }
                    $vName = mb_strtolower(trim($variant->name));
                    if ($vName !== '' && (str_contains($cleanPhrase, $vName) || str_contains($filteredPhrase, $vName))) {
                        $compositeScore += 15.0;
                        break;
                    }
                }
            }

            if ($compositeScore >= 45.0 && ($queryCoverage >= 0.60 || count($queryTokens) === 1)) {
                $scoredCandidates[] = [
                    'item' => $item,
                    'score' => $compositeScore,
                    'queryCoverage' => $queryCoverage,
                    'matchedTokens' => $matchedQueryTokens,
                    'matchType' => 'token_match',
                ];
            }
        }

        if (empty($scoredCandidates)) {
            return ['status' => 'unmatched'];
        }

        usort($scoredCandidates, fn ($a, $b) => $b['score'] <=> $a['score']);

        $top = $scoredCandidates[0];
        $second = $scoredCandidates[1] ?? null;

        // Check if top candidate is unambiguous
        if ($top['score'] >= 75.0) {
            if ($second === null || ($top['score'] - $second['score']) >= 15.0 || ($top['queryCoverage'] >= 0.99 && $second['queryCoverage'] < 0.6)) {
                return [
                    'status' => 'resolved',
                    'item' => $top['item'],
                    'score' => $top['score'],
                    'source' => $top['matchType'],
                ];
            }
        }

        if ($top['score'] >= 55.0 && $second === null) {
            return [
                'status' => 'resolved',
                'item' => $top['item'],
                'score' => $top['score'],
                'source' => $top['matchType'],
            ];
        }

        // Multiple matching candidates within score range -> ambiguous
        $ambiguousItems = array_map(fn ($c) => $c['item'], array_filter($scoredCandidates, fn ($c) => $c['score'] >= 45.0));

        return [
            'status' => 'ambiguous',
            'candidate_items' => array_values($ambiguousItems),
            'top_item' => $top['item'],
            'score' => $top['score'],
        ];
    }

    /**
     * Split a multi-item customer message into discrete segment spans.
     *
     * @return array<int, string>
     */
    public function splitCustomerTextIntoSegments(string $customerText): array
    {
        $clean = trim($customerText);
        if ($clean === '') {
            return [];
        }

        // 1. Initial split by explicit punctuation and conjunctions
        $numPattern = '\d+|ek|ik|do|teen|tin|char|chaar|paanch|panch|chhe|che|saat|aath|nau|das|one|two|three|four|five|six|seven|eight|nine|ten';
        // Protect relative addition phrases like "ek aur", "do aur", "\d+ aur", "1 or" so "aur/or" is not treated as item conjunction
        $protected = (string) preg_replace('/(\b(?:'.$numPattern.')\s+)(?:aur|or)\b/iu', '$1__RELATIVE_MORE__', $clean);

        $pattern = '/(?:\r?\n|;|,|\+|\&|\||\b(?:aur\s+phir|or\s+phir|sath\s+mein|sath\s+me|ke\s+sath|aur|and|plus|phir|or)\b)/iu';
        $rawSegments = preg_split($pattern, $protected);

        $rawSegments = array_map(function ($s) {
            return str_replace('__RELATIVE_MORE__', 'aur', $s);
        }, $rawSegments ?: []);

        $refinedSegments = [];

        $actions = 'kr\s*do|kar\s*do|kardo|krdo|chahiye|mangwa\s*do|pack\s*kr\s*do|bhej\s*do|dedo|de\s*do';
        $quantities = '\d+|ek|do|teen|char|paanch|one|two|three|four|five';
        $addressMarkers = 'street|st\.?|gali|lane|road|rd\.?|house|hno|h#|makan|flat|apt\.?|apartment|floor|sector|sec\.?|phase|block|plot|unit|colony|deliver\s+to|delivery\s+at|delivery\s+address';
        $paymentMarkers = 'cod|cash\s+on\s+delivery|pay\s+on\s+delivery|online\s+pay(?:ment)?|card|jazzcash|easypaisa|nayapay|sadapay|bank\s+transfer|advance\s+payment';

        foreach ($rawSegments as $raw) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                continue;
            }

            // Split on address or payment boundary when preceded by item/locality text e.g. "1 Zinger Burger Street 5" -> "1 Zinger Burger", "Street 5" or "dragon roll cod pe" -> "dragon roll", "cod pe"
            $boundarySplit = (string) preg_replace(
                '/(?<=[a-zA-Z\x{0600}-\x{06FF}0-9])\s+(?=\b(?:(?:'.$addressMarkers.')\s*#?\s*[a-z0-9\-]+|deliver\s+to|delivery\s+at|delivery\s+address|(?:'.$paymentMarkers.')(?:\s+(?:pe|par|per|se|me|mein|k\s+sath|ke\s+sath))?)\b)/iu',
                '#SPLIT#',
                $trimmed
            );
            $boundarySubSegments = explode('#SPLIT#', $boundarySplit);

            foreach ($boundarySubSegments as $addrSub) {
                $addrTrimmed = trim($addrSub);
                if ($addrTrimmed === '') {
                    continue;
                }

                // Check if within this segment there are multiple item commands separated by action verbs
                $actionReplaced = (string) preg_replace('/(\b(?:'.$actions.')\b)\s+(\b(?:'.$quantities.')\b)/iu', '$1#SPLIT#$2', $addrTrimmed);
                $actionSubSegments = explode('#SPLIT#', $actionReplaced);

                foreach ($actionSubSegments as $sub) {
                    $subTrimmed = trim($sub);
                    if ($subTrimmed === '') {
                        continue;
                    }

                    // Check for embedded quantity boundary e.g. "biryani 2 pizza" (do not split trailing action commands like "medium 2 krdo")
                    $actionWords = 'kr\s*do|kar\s*do|kardo|krdo|chahiye|mangwa\s*do|pack\s*kr\s*do|bhej\s*do|dedo|de\s*do';
                    if (! preg_match('/(?:\d+|ek|do|teen|char|paanch|one|two|three|four|five)\s*(?:'.$actionWords.')\b/iu', $subTrimmed)) {
                        $numReplaced = (string) preg_replace('/([a-zA-Z\x{0600}-\x{06FF}]{3})\s+((\d+|ek|do|teen|char|paanch|one|two|three|four|five)\s+[a-zA-Z\x{0600}-\x{06FF}]+)/iu', '$1#SPLIT#$2', $subTrimmed);
                    } else {
                        $numReplaced = $subTrimmed;
                    }
                    $numSubSegments = explode('#SPLIT#', $numReplaced);

                    foreach ($numSubSegments as $nSub) {
                        $nTrimmed = trim($nSub);
                        if ($nTrimmed !== '') {
                            $refinedSegments[] = $nTrimmed;
                        }
                    }
                }
            }
        }

        return $refinedSegments;
    }

    /**
     * Extract quantity from an individual item segment span.
     */
    public function extractSegmentQuantity(string $segmentText): int
    {
        $clean = mb_strtolower(trim($segmentText));

        // Strip address patterns with numbers so address numbers (Street 5, Phase 2, Unit 7) are never classified as item quantities
        $cleanWithoutAddress = (string) preg_replace(
            '/\b(?:street|st\.?|phase|sector|sec\.?|block|plot|unit|house|hno|h#|makan|flat|apt\.?|apartment|floor|shop|plaza|gali|gate|lane|road|rd\.?)\s*#?\s*[a-z0-9\-]+/iu',
            ' ',
            $clean
        );

        // Strip order action verbs so words like "kar do" / "kr do" are not parsed as numeral "do" (2)
        $cleanWithoutAddress = (string) preg_replace(
            '/\b(?:kar|kr|karo|kardo|krdo|bhej|mangwa|de|pack)\s+do\b/iu',
            ' ',
            $cleanWithoutAddress
        );

        // 1. Explicit digits at start or end
        if (preg_match('/(?:^|[^\d\w])(\d+)\s*(?:x|pcs|pieces)?(?:\s+|$)/iu', $cleanWithoutAddress, $m)) {
            $val = (int) $m[1];
            if ($val > 0 && $val <= 100) {
                return $val;
            }
        }

        // 2. Word numerals in Urdu / English
        $wordsMap = [
            'ek' => 1, 'ik' => 1, 'one' => 1,
            'do' => 2, 'two' => 2,
            'teen' => 3, 'tin' => 3, 'three' => 3,
            'char' => 4, 'chaar' => 4, 'four' => 4,
            'paanch' => 5, 'panch' => 5, 'five' => 5,
            'chhe' => 6, 'che' => 6, 'six' => 6,
            'saat' => 7, 'seven' => 7,
            'aath' => 8, 'eight' => 8,
            'nau' => 9, 'nine' => 9,
            'das' => 10, 'ten' => 10,
        ];

        foreach ($wordsMap as $word => $val) {
            if (preg_match('/(?:^|[^\w])'.preg_quote($word, '/').'(?:\s+|$|[^\w])/iu', $cleanWithoutAddress)) {
                return $val;
            }
        }

        return 1;
    }

    private function startsWithQuantityAndText(string $segmentText): bool
    {
        return (bool) preg_match('/^\s*(?:\d+|ek|do|teen|char|paanch|one|two|three|four|five)\s*(?:x\s*)?[\p{L}]/iu', $segmentText);
    }

    /**
     * Check if a segment has explicit structured address patterns or fulfillment landmark keywords.
     */
    public function isStructuredAddressOrLandmark(string $segmentText): bool
    {
        $clean = mb_strtolower(trim($segmentText));
        if ($clean === '') {
            return false;
        }

        // An unmatched quantity-bearing segment may be an item; never silently treat it as an address.
        if ($this->startsWithQuantityAndText($clean)) {
            return false;
        }

        // Structured address with numbers / letters (e.g. "Street 5", "Phase 2", "House 12", "Block B", "Sector F-7")
        $addressStructuredPattern = '/\b(?:street|st\.?|gali|lane|road|rd\.?|house|hno|h#|makan|flat|apt\.?|apartment|floor|unit|bldg|building|shop|plaza|sector|sec\.?|phase|block|plot|colony|society|town|scheme|mohallah|area|gate|chowk)\s*#?\s*[a-z0-9\-]+/iu';
        if (preg_match($addressStructuredPattern, $clean)) {
            return true;
        }

        // Address landmarks & fulfillment directives (e.g. "near hospital", "opposite mosque", "deliver to...", "call before arriving")
        $addressKeywordPattern = '/\b(?:deliver\s+to|delivery\s+at|delivery\s+address|delivery|deliver|pickup|pick\s+up|takeaway|take\s+away|near|opposite|opp\.?|behind|beside|ke\s+paas|ke\s+pas|k\s+pas|k\s+paas|samne|ke\s+samne|call\s+before\s+arriving|call\s+krna|call\s+karna|jaldi\s+lana|jaldi\s+bhejo|address|pata|dropoff|drop\s+off)\b/iu';
        if (preg_match($addressKeywordPattern, $clean)) {
            return true;
        }

        return false;
    }

    /**
     * Determine if a text segment represents direct delivery address, fulfillment, payment,
     * or conversational routing context.
     */
    public function isDirectContextSegment(string $segmentText): bool
    {
        $clean = mb_strtolower(trim($segmentText));
        if ($clean === '') {
            return true;
        }

        // A quantity-bearing unknown item must fail closed rather than disappear into context.
        if ($this->startsWithQuantityAndText($clean)) {
            return false;
        }

        // 1. Dedicated payment methods & payment particles (anchored so partial matches with items don't falsely match)
        $paymentPattern = '/^(?:cod|cash\s+on\s+delivery|pay\s+on\s+delivery|online\s+pay(?:ment)?|card|jazzcash|easypaisa|nayapay|sadapay|bank\s+transfer|advance\s+payment|cash)(?:\s+(?:pe|par|per|se|me|mein|k\s+sath|ke\s+sath))?$/iu';
        if (preg_match($paymentPattern, $clean)) {
            return true;
        }

        // 2. Structured address or landmark
        if ($this->isStructuredAddressOrLandmark($clean)) {
            return true;
        }

        // 3. Standalone conversational pleasantries / filler
        $fillerPattern = '/^(?:please|plz|shukriya|thanks|thank\s+you|ok|theek\s+hai|thik\s+hai|ji|haan|yes|no|bhai|yar|yaar)$/iu';
        if (preg_match($fillerPattern, $clean)) {
            return true;
        }

        return false;
    }

    /**
     * Determine if an unmatched segment is a credible continuation of an already active address clause.
     */
    public function isAddressContinuationSegment(string $segmentText, bool $addressClauseActive, ?Conversation $conversation = null): bool
    {
        if (! $addressClauseActive) {
            return false;
        }

        $clean = mb_strtolower(trim($segmentText));
        if ($clean === '') {
            return true;
        }

        // Unknown quantity-bearing items cannot be silently absorbed into an address.
        if ($this->startsWithQuantityAndText($clean)) {
            return false;
        }

        // Must not start with numeral/quantity (e.g. "1 ...", "2 ...", "ek ...")
        if (preg_match('/^(?:\d+|ek|do|teen|char|paanch|one|two|three|four|five)\b/iu', $clean)) {
            return false;
        }

        // Credible evidence of being a geographical locality / area continuation:
        // A) Suffixes typical of geographical locality names
        if (preg_match('/\b[a-z\x{0600}-\x{06FF}]+(?:abad|town|colony|society|scheme|city|cantt|gate|chowk|road|street|nagar|bazaar|market|plaza|heights|villas)\b/iu', $clean)) {
            return true;
        }

        // B) A short locality already present in the customer's saved address.
        // Unknown short text must remain unmatched, not be silently classified as an address.
        if (preg_match('/^[a-z\x{0600}-\x{06FF}\s\.\,\-]+$/iu', $clean) && str_word_count($clean) <= 3) {
            $savedAddress = trim((string) ($conversation?->customer?->delivery_address ?? ''));
            $conversationAddress = trim((string) data_get($conversation?->metadata, 'delivery_address', ''));

            return ($savedAddress !== '' && mb_stripos($savedAddress, $clean) !== false)
                || ($conversationAddress !== '' && mb_stripos($conversationAddress, $clean) !== false);
        }

        return false;
    }

    /**
     * Determine if a text segment represents delivery address, fulfillment, payment,
     * or conversational routing context rather than an intended menu item.
     */
    public function isDeliveryOrPaymentContextSegment(string $segmentText, bool $hasContextInMessage = false): bool
    {
        return $this->isDirectContextSegment($segmentText);
    }

    /**
     * Authoritatively parse a multi-item customer order message into a structured batch plan.
     *
     * @return array{status: string, items?: array, segments?: array, unavailable_item?: mixed, candidate_items?: array, item?: mixed, quantity?: int}
     */
    public function parseMultiItemOrder(string $businessId, string $customerText, ?Conversation $conversation = null, array $excludedSegments = []): array
    {
        $segments = $this->splitCustomerTextIntoSegments($customerText);
        if (empty($segments)) {
            return [
                'status' => 'unmatched',
                'segments' => [],
                'items' => [],
            ];
        }

        $availableItems = MenuItem::where('business_id', $businessId)
            ->with(['variants', 'addOns', 'category'])
            ->get();

        $activeDeals = MenuDeal::where('business_id', $businessId)
            ->with(['items.menuItem.variants'])
            ->get();

        $parsedSegments = [];
        $hasUnavailable = false;
        $unavailableItem = null;
        $hasAmbiguous = false;
        $ambiguousCandidates = [];
        $hasVariantRequired = false;
        $variantRequiredItem = null;
        $variantRequiredQty = 1;
        $hasUnmatched = false;
        $unmatchedSegments = [];
        $resolvedItems = [];
        $addressClauseActive = false;

        $excludedKeys = array_map(static fn (string $span) => mb_strtolower(trim($span)), $excludedSegments);
        foreach ($segments as $segment) {
            if (in_array(mb_strtolower(trim($segment)), $excludedKeys, true)) {
                $parsedSegments[] = [
                    'span' => $segment,
                    'status' => 'excluded_by_bot',
                    'quantity' => 0,
                ];

                continue;
            }

            $qty = $this->extractSegmentQuantity($segment);

            // A catalog name embedded in conversational text is stronger evidence
            // than phrase similarity. Keep the existing ambiguity path when more
            // than one menu name appears in the same segment.
            $exactNameMatches = $availableItems->filter(function (MenuItem $item) use ($segment) {
                $name = trim((string) $item->name);

                return $name !== '' && mb_stripos($segment, $name) !== false;
            })->values();
            $itemMatch = $exactNameMatches->count() === 1
                ? ['status' => 'resolved', 'item' => $exactNameMatches->first(), 'source' => 'exact_name_in_segment']
                : $this->matchPhraseToMenuItems($availableItems, $segment);

            if ($itemMatch['status'] === 'resolved') {
                $addressClauseActive = false;
                /** @var MenuItem $item */
                $item = $itemMatch['item'];

                if (! $item->is_available) {
                    $hasUnavailable = true;
                    $unavailableItem = $item;
                    $parsedSegments[] = [
                        'span' => $segment,
                        'status' => 'unavailable',
                        'item' => $item,
                        'quantity' => $qty,
                    ];

                    continue;
                }

                // Check variants
                $availableVariants = ($item->variants ?? collect())->filter(fn ($v) => $v->is_available !== false)->values();
                $resolvedVariantId = null;
                $resolvedVariantName = null;

                if ($availableVariants->count() > 1) {
                    $groundedVariant = $this->resolveGroundedVariant($item, $segment, $conversation);
                    if ($groundedVariant) {
                        $resolvedVariantId = (string) $groundedVariant['variant']->id;
                        $resolvedVariantName = $groundedVariant['variant']->name;
                    } else {
                        $hasVariantRequired = true;
                        $variantRequiredItem = $item;
                        $variantRequiredQty = $qty;
                        $parsedSegments[] = [
                            'span' => $segment,
                            'status' => 'variant_required',
                            'item' => $item,
                            'quantity' => $qty,
                            'available_variants' => $availableVariants,
                        ];

                        continue;
                    }
                }

                // Check add-ons for this segment
                $resolvedAddOnIds = [];
                if ($item->addOns && $item->addOns->isNotEmpty()) {
                    foreach ($item->addOns as $addOn) {
                        $otherAddonNames = $item->addOns->where('id', '!=', $addOn->id)->pluck('name')->all();
                        if ($this->textMatchesAddon($segment, $addOn->name, $otherAddonNames) && $addOn->is_available) {
                            $resolvedAddOnIds[] = (string) $addOn->id;
                        }
                    }
                }

                $resolvedItems[] = [
                    'span' => $segment,
                    'item' => $item,
                    'item_id' => (string) $item->id,
                    'name' => (string) $item->name,
                    'quantity' => $qty,
                    'variant_id' => $resolvedVariantId,
                    'variant_name' => $resolvedVariantName,
                    'add_on_ids' => $resolvedAddOnIds,
                    'unit_price' => (float) $item->price,
                    'is_deal' => false,
                ];

                $parsedSegments[] = [
                    'span' => $segment,
                    'status' => 'resolved',
                    'item' => $item,
                    'quantity' => $qty,
                ];

                continue;
            }

            // If not matched as MenuItem, check MenuDeals
            $dealMatch = $this->matchPhraseToMenuItems($activeDeals, $segment);
            if ($dealMatch['status'] === 'resolved') {
                $addressClauseActive = false;
                /** @var MenuDeal $deal */
                $deal = $dealMatch['item'];
                if (! $deal->is_available) {
                    $hasUnavailable = true;
                    $unavailableItem = $deal;
                    $parsedSegments[] = [
                        'span' => $segment,
                        'status' => 'unavailable',
                        'deal' => $deal,
                        'quantity' => $qty,
                    ];

                    continue;
                }

                $resolvedItems[] = [
                    'span' => $segment,
                    'deal' => $deal,
                    'deal_id' => (string) $deal->id,
                    'name' => (string) $deal->name,
                    'quantity' => $qty,
                    'unit_price' => (float) $deal->price,
                    'is_deal' => true,
                ];

                $parsedSegments[] = [
                    'span' => $segment,
                    'status' => 'resolved',
                    'deal' => $deal,
                    'quantity' => $qty,
                ];

                continue;
            }

            if ($itemMatch['status'] === 'ambiguous') {
                $addressClauseActive = false;
                $hasAmbiguous = true;
                $ambiguousCandidates = $itemMatch['candidate_items'];
                $parsedSegments[] = [
                    'span' => $segment,
                    'status' => 'ambiguous',
                    'candidate_items' => $itemMatch['candidate_items'],
                    'quantity' => $qty,
                ];

                continue;
            }

            // If not matched as MenuItem or Deal, check if it's direct delivery address or payment context
            if ($this->isDirectContextSegment($segment)) {
                if ($this->isStructuredAddressOrLandmark($segment)) {
                    $addressClauseActive = true;
                }
                $parsedSegments[] = [
                    'span' => $segment,
                    'status' => 'context',
                    'context_type' => 'delivery_or_payment',
                ];

                continue;
            }

            // Check if it's a credible continuation of an already active address clause
            if ($this->isAddressContinuationSegment($segment, $addressClauseActive, $conversation)) {
                $parsedSegments[] = [
                    'span' => $segment,
                    'status' => 'context',
                    'context_type' => 'address_continuation',
                ];

                continue;
            }

            $hasUnmatched = true;
            $unmatchedSegments[] = $segment;
            $addressClauseActive = false;
            $parsedSegments[] = [
                'span' => $segment,
                'status' => 'unmatched',
                'quantity' => $qty,
            ];
        }

        if ($hasUnavailable) {
            return [
                'status' => 'has_unavailable',
                'unavailable_item' => $unavailableItem,
                'segments' => $parsedSegments,
                'items' => $resolvedItems,
            ];
        }

        if ($hasVariantRequired) {
            return [
                'status' => 'has_variant_required',
                'item' => $variantRequiredItem,
                'quantity' => $variantRequiredQty,
                'segments' => $parsedSegments,
                'items' => $resolvedItems,
                'has_ambiguous' => $hasAmbiguous,
                'ambiguous_candidates' => $ambiguousCandidates,
            ];
        }

        if ($hasAmbiguous) {
            return [
                'status' => 'has_ambiguous',
                'candidate_items' => $ambiguousCandidates,
                'segments' => $parsedSegments,
                'items' => $resolvedItems,
            ];
        }

        if ($hasUnmatched) {
            return [
                'status' => 'has_unmatched',
                'unmatched_segments' => $unmatchedSegments,
                'segments' => $parsedSegments,
                'items' => [],
            ];
        }

        if (! empty($resolvedItems)) {
            return [
                'status' => 'all_resolved',
                'items' => $resolvedItems,
                'segments' => $parsedSegments,
            ];
        }

        return [
            'status' => 'unmatched',
            'segments' => $parsedSegments,
            'items' => [],
        ];
    }

    /**
     * Reset greeting state when dialogue lifecycle restarts.
     */
    public function resetGreeting(Conversation $conversation): void
    {
        $metadata = $conversation->metadata ?? [];
        if (isset($metadata['greeted_at'])) {
            unset($metadata['greeted_at']);
            $conversation->metadata = $metadata;
            $conversation->save();
        }
    }
}
