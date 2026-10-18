<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AddToCartTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService,
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder
    ) {}

    public function getName(): string
    {
        return 'Add_To_Cart';
    }

    public function getDescription(): string
    {
        return 'Add an item from the menu to the active cart with quantity. Always provide the canonical item_id from Search_Catalog.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'item_id' => [
                    'type' => 'STRING',
                    'description' => 'The canonical menu item ID obtained from Search_Catalog, or item name.',
                ],
                'quantity' => [
                    'type' => 'INTEGER',
                    'description' => 'Quantity of the item to add (minimum 1). Defaults to 1.',
                ],
                'variant_id' => [
                    'type' => 'STRING',
                    'description' => 'Optional variant ID (UUID) or variant name for items with size/variant options. Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                ],
                'add_on_ids' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'STRING',
                    ],
                    'description' => 'Optional list of add-on IDs (UUIDs) or add-on names for extra add-ons/toppings. Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                ],
                'add_ons' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => ['type' => 'STRING'],
                            'quantity' => ['type' => 'INTEGER'],
                        ],
                    ],
                    'description' => 'Optional list of configured add-ons with independent quantities (e.g. [{"name": "<configured add-on>", "quantity": 2}]). Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                ],
                'special_instructions' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer notes or special preparation instructions.',
                ],
            ],
            'required' => ['item_id'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (! $businessId || ! $conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        // 0. Defense-in-depth: Verify capability
        $business = Business::find($businessId);
        if ($business && ! $business->hasFeature('order_placement')) {
            return [
                'error' => 'ORDER_PLACEMENT_DISABLED',
                'message' => 'Automated ordering is currently unavailable for this store.',
            ];
        }

        if ($business) {
            try {
                $this->cartService->assertMutationAllowed($business);
            } catch (\InvalidArgumentException $e) {
                return ['success' => false, 'error' => 'BUSINESS_CLOSED', 'message' => $e->getMessage()];
            }
        }

        // Defense-in-depth: Reject mutations in diagnostic read-only mode
        if (! empty($context['diagnostic_read_only'])) {
            return [
                'success' => false,
                'error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE',
                'message' => 'Mutations are strictly prohibited in diagnostic read-only mode.',
            ];
        }

        $conversation = Conversation::find($conversationId);
        $customerText = $context['incoming_text'] ?? null;
        $incomingMessageId = $context['incoming_message_id'] ?? null;
        $isTrustedProgrammatic = ! empty($context['trusted_programmatic_context']) && $context['trusted_programmatic_context'] === true;

        if ($customerText === null && ! $isTrustedProgrammatic) {
            return [
                'success' => false,
                'error' => 'CUSTOMER_GROUNDING_CONTEXT_REQUIRED',
                'message' => 'Customer text or explicit trusted programmatic context is required for transactional operations.',
            ];
        }

        // Persistent message-scoped idempotency check: prevent duplicate cart additions on webhook retries or parallel model tool calls
        if ($conversation && ! empty($incomingMessageId)) {
            $committed = $conversation->metadata['committed_cart_batches'] ?? [];
            if (in_array((string) $incomingMessageId, $committed, true)) {
                $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
                $formatted = $this->cartService->formatForAi($cart);

                return array_merge([
                    'success' => true,
                    'idempotent_replay' => true,
                    'message' => 'Cart already updated for this message.',
                ], $formatted);
            }
        }

        $rawItemId = trim((string) ($args['item_id'] ?? ''));
        $instructions = isset($args['special_instructions']) ? trim((string) $args['special_instructions']) : null;
        $proposedQuantity = max((int) ($args['quantity'] ?? 1), 1);

        // In normal write mode, clear expired pending clarification from conversation
        if ($conversation) {
            $this->grounder->getPendingClarification($conversation);
        }

        if ($customerText !== null) {
            // Check for multi-item order intent in customer text (only when customer text contains multiple items / segments)
            $batchPlan = $this->grounder->parseMultiItemOrder($businessId, $customerText, $conversation);

            if (count($batchPlan['segments'] ?? []) > 1) {
                if ($batchPlan['status'] === 'has_unavailable') {
                    $unItem = $batchPlan['unavailable_item'];
                    $unName = $unItem->name ?? 'Requested item';

                    return [
                        'success' => false,
                        'error' => 'ITEM_UNAVAILABLE',
                        'message' => "Menu item '{$unName}' is currently sold out.",
                    ];
                }

                if ($batchPlan['status'] === 'has_ambiguous') {
                    $candidateItems = collect($batchPlan['candidate_items'] ?? [])->map(fn ($i) => [
                        'id' => (string) $i->id,
                        'name' => $i->name,
                    ])->values()->all();

                    if ($conversation) {
                        $this->grounder->storePendingItemClarification(
                            $conversation,
                            $batchPlan['candidate_items'] ?? [],
                            $proposedQuantity,
                            $batchPlan['segments'] ?? []
                        );
                    }

                    return [
                        'success' => false,
                        'clarification_required' => true,
                        'error' => 'ITEM_SELECTION_REQUIRED',
                        'candidate_items' => $candidateItems,
                        'message' => 'Multiple menu items match your request ('.collect($candidateItems)->pluck('name')->implode(', ').'). Please specify which item you prefer.',
                    ];
                }

                if ($batchPlan['status'] === 'has_variant_required') {
                    $vItem = $batchPlan['item'];
                    $vQty = $batchPlan['quantity'] ?? $proposedQuantity;
                    if ($conversation) {
                        $this->grounder->storePendingVariantClarification($conversation, $vItem, $vQty, $instructions, $customerText);
                    }
                    $variantOptions = $vItem->variants->filter(fn ($v) => $v->is_available !== false)->map(fn ($v) => [
                        'variant_id' => (string) $v->id,
                        'name' => $v->name,
                        'price' => (float) ($v->price_override ?? $vItem->price),
                    ])->values()->all();
                    $variantNames = $vItem->variants->pluck('name')->implode(', ');

                    return [
                        'success' => false,
                        'clarification_required' => true,
                        'error' => 'VARIANT_SELECTION_REQUIRED',
                        'message' => "'{$vItem->name}' has multiple sizes/variants ({$variantNames}). Please ask customer which variant they prefer before adding to cart. (Quantity: {$vQty}).",
                        'menu_item_id' => (string) $vItem->id,
                        'item_name' => (string) $vItem->name,
                        'quantity' => $vQty,
                        'available_variants' => $variantOptions,
                    ];
                }

                if ($batchPlan['status'] === 'has_unmatched') {
                    $unmatchedSegments = $batchPlan['unmatched_segments'] ?? [];

                    if (! empty($rawItemId)) {
                        $targetItem = MenuItem::where('business_id', $businessId)
                            ->with(['variants', 'addOns'])
                            ->find($rawItemId);

                        if ($targetItem) {
                            $trulyUnmatched = [];
                            foreach ($unmatchedSegments as $unSeg) {
                                if (! $this->isSegmentVariantOrAddon($unSeg, $targetItem, $conversation)) {
                                    $trulyUnmatched[] = $unSeg;
                                }
                            }

                            if (empty($trulyUnmatched)) {
                                $unmatchedSegments = [];
                            } else {
                                $unmatchedSegments = $trulyUnmatched;
                            }
                        }
                    }

                    if (! empty($unmatchedSegments)) {
                        $unmatchedList = implode(', ', $unmatchedSegments);

                        return [
                            'success' => false,
                            'clarification_required' => true,
                            'error' => 'UNMATCHED_ITEMS_IN_BATCH',
                            'unmatched_segments' => $unmatchedSegments,
                            'message' => "Could not find menu items for: {$unmatchedList}. Zero items were added to cart. Please specify which item you would like.",
                        ];
                    }
                }

                if ($batchPlan['status'] === 'all_resolved') {
                    // Atomic transactional execution of complete multi-item batch with row lock and concurrency-safe idempotency
                    try {
                        $cartResult = DB::transaction(function () use ($businessId, $conversationId, $batchPlan, $incomingMessageId, $instructions) {
                            $lockedConv = Conversation::where('id', $conversationId)->lockForUpdate()->first();
                            if ($lockedConv && ! empty($incomingMessageId)) {
                                $committed = $lockedConv->metadata['committed_cart_batches'] ?? [];
                                if (in_array((string) $incomingMessageId, $committed, true)) {
                                    $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);

                                    return [
                                        'cart' => $cart,
                                        'is_replay' => true,
                                    ];
                                }
                            }

                            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
                            foreach ($batchPlan['items'] as $itemSpec) {
                                if (! empty($itemSpec['is_deal'])) {
                                    $this->cartService->addDeal($cart, (string) $itemSpec['deal_id'], (int) $itemSpec['quantity']);
                                } else {
                                    $this->cartService->addItem(
                                        $cart,
                                        (string) $itemSpec['item_id'],
                                        (int) $itemSpec['quantity'],
                                        $itemSpec['variant_id'] ?? null,
                                        $itemSpec['add_on_ids'] ?? [],
                                        $instructions
                                    );
                                }
                            }

                            if ($lockedConv) {
                                $metadata = $lockedConv->metadata ?? [];
                                unset($metadata['pending_clarification']);
                                if (! empty($incomingMessageId)) {
                                    $committed = $metadata['committed_cart_batches'] ?? [];
                                    $committed[] = (string) $incomingMessageId;
                                    $metadata['committed_cart_batches'] = array_values(array_unique($committed));
                                }
                                $lockedConv->metadata = $metadata;
                                $lockedConv->save();
                            }

                            return [
                                'cart' => $cart,
                                'is_replay' => false,
                            ];
                        });

                        if ($conversation) {
                            $this->grounder->clearPendingClarification($conversation);
                        }

                        $cart = $cartResult['cart']->fresh(['items.menuItem', 'items.variant']);
                        $formatted = $this->cartService->formatForAi($cart);

                        if (! empty($cartResult['is_replay'])) {
                            return array_merge([
                                'success' => true,
                                'idempotent_replay' => true,
                                'message' => 'Cart already updated for this message.',
                            ], $formatted);
                        }

                        $addedSummary = collect($batchPlan['items'])->map(fn ($i) => "{$i['quantity']} {$i['name']}")->implode(', ');

                        return array_merge([
                            'success' => true,
                            'items_added' => $batchPlan['items'],
                            'added_item' => [
                                'name' => $batchPlan['items'][0]['name'],
                                'quantity' => $batchPlan['items'][0]['quantity'],
                                'unit_price' => (float) $batchPlan['items'][0]['unit_price'],
                            ],
                            'message' => "{$addedSummary} note kar liye gaye hain! Total: {$formatted['total']} PKR.",
                        ], $formatted);
                    } catch (\Throwable $e) {
                        return [
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            $itemResolution = $this->grounder->resolveGroundedMenuItem(
                $businessId,
                $rawItemId ?: null,
                $customerText,
                $conversation,
                $proposedQuantity,
                $isTrustedProgrammatic
            );

            if ($itemResolution['status'] === 'unmatched') {
                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => $itemResolution['error'] ?? 'ITEM_GROUNDING_REQUIRED',
                    'message' => $itemResolution['message'] ?? 'No menu item could be grounded from customer message. Please ask customer which item they would like.',
                ];
            }

            if ($itemResolution['status'] === 'ambiguous') {
                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => $itemResolution['error'] ?? 'ITEM_SELECTION_REQUIRED',
                    'candidate_items' => collect($itemResolution['candidate_items'] ?? [])->map(fn ($i) => [
                        'id' => (string) $i->id,
                        'name' => $i->name,
                    ])->values()->all(),
                    'preserved_quantity' => $itemResolution['quantity'] ?? $proposedQuantity,
                    'message' => $itemResolution['message'] ?? 'Multiple menu items match your request. Please specify which item you prefer.',
                ];
            }

            $menuItem = $itemResolution['item'];
            $groundedItemQuantity = $itemResolution['quantity'];
        } else {
            // Trusted programmatic direct execution
            if (empty($rawItemId) && $conversation) {
                $pending = $this->grounder->getPendingClarification($conversation);
                if ($pending && ! empty($pending['menu_item_id'])) {
                    $rawItemId = $pending['menu_item_id'];
                }
            }

            if (empty($rawItemId)) {
                return ['error' => 'item_id is required to add an item to cart.'];
            }

            $menuItem = null;
            if (Str::isUuid($rawItemId)) {
                $menuItem = MenuItem::where('business_id', $businessId)->with(['variants', 'addOns'])->find($rawItemId);
            }
            if (! $menuItem) {
                $menuItem = MenuItem::where('business_id', $businessId)
                    ->with(['variants', 'addOns'])
                    ->where(function ($q) use ($rawItemId) {
                        $q->where('name', 'like', "%{$rawItemId}%")
                            ->orWhere('description', 'like', "%{$rawItemId}%");
                    })
                    ->first();
            }

            if (! $menuItem) {
                $dealExists = MenuDeal::where('business_id', $businessId)
                    ->where(function ($q) use ($rawItemId) {
                        if (Str::isUuid($rawItemId)) {
                            $q->where('id', $rawItemId);
                        }
                        $q->orWhere('name', 'like', "%{$rawItemId}%");
                    })
                    ->first();

                if ($dealExists) {
                    return [
                        'error' => "'{$dealExists->name}' is a combo deal, not an individual menu item. Please use the Add_Deal_To_Cart tool with deal_id to add deals to the cart.",
                    ];
                }

                return [
                    'error' => "Menu item '{$rawItemId}' does not exist on the menu. Please verify with Search_Catalog first.",
                ];
            }

            $groundedItemQuantity = $proposedQuantity;
        }

        if (! $menuItem->is_available) {
            return [
                'error' => "Menu item '{$menuItem->name}' is currently sold out.",
            ];
        }

        // Ground Item Quantity: LLM numeric arguments are UNTRUSTED intent
        $pending = $conversation ? $this->grounder->peekPendingClarification($conversation) : null;
        $preservedQty = ($pending && ($pending['type'] ?? '') === 'variant_selection' && (string) ($pending['menu_item_id'] ?? '') === (string) $menuItem->id)
            ? (int) ($pending['quantity'] ?? 0)
            : null;

        if ($preservedQty === null && ($itemResolution['source'] ?? '') === 'pending_clarification' && ! empty($itemResolution['quantity'])) {
            $preservedQty = (int) $itemResolution['quantity'];
        }

        $quantity = $this->grounder->resolveGroundedItemQuantity($customerText, $menuItem->name, $groundedItemQuantity, true, $preservedQty);

        // If the item has variants and customer specified compound variant distribution in text (e.g. "1 large aur 1 jumbo", "1 l or 1 j"),
        // ground the quantity to the sum of explicitly stated variant quantities.
        if ($preservedQty === null && $menuItem->variants->isNotEmpty() && $customerText !== null) {
            $variantTotal = $this->grounder->getExplicitVariantTotalFromText($menuItem, $customerText);
            if ($variantTotal !== null && $variantTotal > 0) {
                $quantity = $variantTotal;
            }
        }

        // Check for ambiguous add-on choice in customer text
        $cleanCustomerText = mb_strtolower(trim($customerText ?? ''));
        if (! empty($cleanCustomerText) && $menuItem->addOns->isNotEmpty()) {
            $matchingAddOns = $menuItem->addOns->filter(function ($a) use ($cleanCustomerText) {
                $aNameLower = mb_strtolower(trim($a->name));
                if (str_contains($cleanCustomerText, $aNameLower)) {
                    return true;
                }
                $words = array_filter(preg_split('/\s+/', $aNameLower), fn ($w) => mb_strlen(trim($w)) >= 3);
                foreach ($words as $w) {
                    if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($w, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanCustomerText)) {
                        return true;
                    }
                }

                return false;
            });

            if ($matchingAddOns->count() > 1) {
                $hasUniqueAddon = false;
                foreach ($matchingAddOns as $a) {
                    $otherNames = $matchingAddOns->where('id', '!=', $a->id)->pluck('name')->all();
                    $uniqueTokens = $this->grounder->getUniqueTokensForEntity($a->name, $otherNames);
                    foreach ($uniqueTokens as $tok) {
                        if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($tok, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanCustomerText)) {
                            $hasUniqueAddon = true;
                            break 2;
                        }
                    }
                }

                if (! $hasUniqueAddon && (! empty($args['add_ons']) || ! empty($args['add_on_ids']))) {
                    return [
                        'success' => false,
                        'clarification_required' => true,
                        'error' => 'ADDON_IDENTITY_AMBIGUOUS',
                        'message' => "Requested add-on is ambiguous for '{$menuItem->name}'. Matches: ".$matchingAddOns->pluck('name')->implode(', ').'. Barah-e-karam batayein konsa add-on chahiye?',
                    ];
                }
            }
        }

        // 1. Resolve Add-ons with Grounding Check (Prevent hallucinated upsells and model mismatch - Pass 1.5)
        $rawAddOns = ! empty($args['add_ons']) && is_array($args['add_ons'])
            ? $args['add_ons']
            : (! empty($args['add_on_ids']) && is_array($args['add_on_ids']) ? $args['add_on_ids'] : []);

        // Independent scan of customer text for configured add-ons
        $customerGroundedAddOns = [];
        if ($customerText !== null && $menuItem->addOns->isNotEmpty()) {
            foreach ($menuItem->addOns as $addOn) {
                $otherAddonNames = $menuItem->addOns->where('id', '!=', $addOn->id)->pluck('name')->all();
                if ($this->grounder->textMatchesAddon($customerText, $addOn->name, $otherAddonNames)) {
                    $customerGroundedAddOns[] = $addOn;
                }
            }
        }

        if (! empty($customerGroundedAddOns)) {
            // Customer explicitly requested add-on(s) in text!
            // Bind directly to customer-grounded add-ons
            $rawAddOns = array_map(fn ($a) => (string) $a->id, $customerGroundedAddOns);
        } else {
            // Customer did NOT match any configured add-on in text.
            // If customerText is provided and not trusted programmatic:
            if (! empty($rawAddOns) && $customerText !== null && ! $isTrustedProgrammatic) {
                // If customer text explicitly attempted to request an add-on that couldn't be matched, do NOT silently drop and mutate parent
                if (preg_match('/\b(with|sath\s*me|ke\s*sath|aur\s*sath|add\s*on|extra\s*(cheese|sauce|dip|mayo))\b/iu', $customerText)) {
                    return [
                        'success' => false,
                        'error' => 'ADDON_SELECTION_MISMATCH',
                        'message' => 'Customer requested an add-on that could not be resolved from menu options. Zero cart mutation performed.',
                    ];
                }
                $rawAddOns = $this->grounder->filterGroundedAddOns($menuItem, $rawAddOns, $customerText);
            }
        }

        $resolvedAddOnIds = [];
        $resolvedAddOnNames = [];
        $resolvedAddOnEntities = [];

        if (! empty($rawAddOns)) {
            foreach ($rawAddOns as $rawAddOn) {
                $rawAddOnId = is_array($rawAddOn) ? ($rawAddOn['name'] ?? $rawAddOn['id'] ?? '') : (string) $rawAddOn;
                $rawAddOnId = trim($rawAddOnId);
                if (empty($rawAddOnId)) {
                    continue;
                }

                $cleanId = trim($rawAddOnId);
                if (preg_match('/^(\d+)\s*x?\s+([a-zA-Z\x{0600}-\x{06FF}].+)$/u', $cleanId, $m)) {
                    $cleanId = trim($m[2]);
                }

                // Strict mutation identity: canonical UUID or exact normalized canonical name
                $matchedAddOn = $menuItem->addOns->firstWhere('id', $cleanId)
                    ?? $menuItem->addOns->first(fn ($a) => (string) $a->id === (string) $cleanId)
                    ?? $menuItem->addOns->first(fn ($a) => mb_strtolower(trim($a->name)) === mb_strtolower(trim($cleanId)));

                if (! $matchedAddOn) {
                    $fuzzyCandidates = $menuItem->addOns->filter(fn ($a) => mb_stripos($a->name, $cleanId) !== false || mb_stripos($cleanId, $a->name) !== false);
                    if ($fuzzyCandidates->count() > 1) {
                        return [
                            'success' => false,
                            'error' => 'ADDON_IDENTITY_AMBIGUOUS',
                            'message' => "Requested add-on '{$rawAddOnId}' is ambiguous for '{$menuItem->name}'. Matches: {$fuzzyCandidates->pluck('name')->implode(', ')}.",
                        ];
                    }
                    if ($fuzzyCandidates->count() === 1) {
                        $matchedAddOn = $fuzzyCandidates->first();
                    }
                }

                if (! $matchedAddOn) {
                    $availableAddOns = $menuItem->addOns->isEmpty()
                        ? 'None'
                        : $menuItem->addOns->pluck('name')->implode(', ');

                    return [
                        'error' => "Requested add-on '{$rawAddOnId}' is not valid for '{$menuItem->name}'. Available add-ons: {$availableAddOns}.",
                    ];
                }

                if (! $matchedAddOn->is_available) {
                    return [
                        'error' => "Add-on '{$matchedAddOn->name}' is currently unavailable.",
                    ];
                }

                $isStructuredArray = is_array($rawAddOn);
                $explicitQty = $isStructuredArray && isset($rawAddOn['quantity']) && is_numeric($rawAddOn['quantity']) && (int) $rawAddOn['quantity'] > 0
                    ? (int) $rawAddOn['quantity']
                    : null;
                $siblingAddonNames = $menuItem->addOns->filter(fn ($a) => (string) $a->id !== (string) $matchedAddOn->id)->pluck('name')->all();
                $derivedQty = $this->grounder->resolveGroundedAddonQuantity($customerText, $matchedAddOn->name, $explicitQty, true, $siblingAddonNames);

                if (! $isStructuredArray && $explicitQty === null && $this->grounder->extractGroundedQuantityFromText($customerText, $matchedAddOn->name, $siblingAddonNames) === null) {
                    $resolvedAddOnIds[] = (string) $matchedAddOn->id;
                } else {
                    $resolvedAddOnIds[] = [
                        'id' => (string) $matchedAddOn->id,
                        'name' => $matchedAddOn->name,
                        'quantity' => $derivedQty,
                    ];
                }
                $resolvedAddOnNames[] = $matchedAddOn->name;

                $resolvedAddOnEntities[] = [
                    'id' => (string) $matchedAddOn->id,
                    'name' => $matchedAddOn->name,
                    'requested_quantity' => $derivedQty,
                    'allocated_quantity' => 0,
                ];
            }
        }

        // 2. Resolve Variant & Enforce Selection Requirement with Grounding
        $availableVariants = ($menuItem->variants ?? collect())->filter(fn ($variant) => $variant->is_available !== false)->values();
        $rawVariantId = ! empty($args['variant_id']) ? trim((string) $args['variant_id']) : null;
        $resolvedVariantId = null;
        $resolvedVariantName = null;

        if ($availableVariants->count() > 1) {
            $pending = $conversation ? $this->grounder->getPendingClarification($conversation) : null;

            // Section 7: Current explicit customer quantity overrides stale pending quantity
            $explicitInText = $this->grounder->extractGroundedQuantityFromText($customerText, $menuItem->name)
                ?? $this->grounder->extractStandaloneQuantityFromText($customerText);

            $requestedQuantity = ($explicitInText !== null && $explicitInText > 0)
                ? $explicitInText
                : ($pending ? (int) ($pending['quantity'] ?? $quantity) : $quantity);

            // If customer specified compound variant distribution in text, derive quantity from the variant sum
            $explicitVariantSum = $this->grounder->getExplicitVariantTotalFromText($menuItem, $customerText);
            if ($explicitVariantSum !== null && $explicitVariantSum > 0) {
                $requestedQuantity = $explicitVariantSum;
            }

            // Check multi-variant distribution (e.g. "1 l or 1 j", "1 large aur 1 jumbo")
            $dist = $this->grounder->resolveVariantDistribution($menuItem, $customerText, $requestedQuantity, $pending);

            if ($dist && $dist['status'] === 'complete') {
                $hasAmbiguousAddons = ! empty($resolvedAddOnIds) && count($dist['allocations']) > 1;

                if ($hasAmbiguousAddons) {
                    foreach ($resolvedAddOnEntities as $entity) {
                        if ($entity['requested_quantity'] === null) {
                            return [
                                'success' => false,
                                'clarification_required' => true,
                                'addon_clarification_required' => true,
                                'error' => 'ADDON_QUANTITY_REQUIRED',
                                'message' => "{$entity['name']} ki quantity batayein ke kitne chahiyein?",
                            ];
                        }
                    }
                }

                $addedSummary = [];

                $distResult = DB::transaction(function () use ($businessId, $conversationId, $menuItem, $dist, $resolvedAddOnIds, $hasAmbiguousAddons, $instructions, $incomingMessageId, &$addedSummary) {
                    $lockedConv = Conversation::where('id', $conversationId)->lockForUpdate()->first();
                    if ($lockedConv && ! empty($incomingMessageId)) {
                        $committed = $lockedConv->metadata['committed_cart_batches'] ?? [];
                        if (in_array((string) $incomingMessageId, $committed, true)) {
                            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);

                            return [
                                'cart' => $cart,
                                'is_replay' => true,
                            ];
                        }
                    }

                    $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
                    foreach ($dist['allocations'] as $alloc) {
                        $this->cartService->addItem(
                            $cart,
                            (string) $menuItem->id,
                            (int) $alloc['quantity'],
                            (string) $alloc['variant']->id,
                            $hasAmbiguousAddons ? [] : $resolvedAddOnIds,
                            $instructions
                        );
                        $addedSummary[] = "{$alloc['quantity']} {$alloc['variant']->name}";
                    }

                    if ($lockedConv) {
                        $metadata = $lockedConv->metadata ?? [];
                        if (! $hasAmbiguousAddons) {
                            unset($metadata['pending_clarification']);
                        }
                        if (! empty($incomingMessageId)) {
                            $committed = $metadata['committed_cart_batches'] ?? [];
                            $committed[] = (string) $incomingMessageId;
                            $metadata['committed_cart_batches'] = array_values(array_unique($committed));
                        }
                        $lockedConv->metadata = $metadata;
                        $lockedConv->save();
                    }

                    return [
                        'cart' => $cart,
                        'is_replay' => false,
                    ];
                });

                if ($conversation) {
                    $this->grounder->clearPendingClarification($conversation);

                    if ($hasAmbiguousAddons) {
                        $conversation->update([
                            'metadata' => array_merge($conversation->metadata ?? [], [
                                'pending_clarification' => [
                                    'type' => 'addon_target_allocation',
                                    'created_at' => now()->toIso8601String(),
                                    'menu_item_id' => (string) $menuItem->id,
                                    'requested_add_ons' => $resolvedAddOnEntities,
                                    'add_ons' => array_column($resolvedAddOnEntities, 'id'),
                                    'add_on' => $resolvedAddOnEntities[0]['name'] ?? null,
                                    'quantity' => $resolvedAddOnEntities[0]['requested_quantity'] ?? 0,
                                ],
                            ]),
                        ]);
                    }
                }

                $cart = $distResult['cart']->fresh(['items.menuItem', 'items.variant']);
                $formatted = $this->cartService->formatForAi($cart);

                if (! empty($distResult['is_replay'])) {
                    return array_merge([
                        'success' => true,
                        'idempotent_replay' => true,
                        'message' => 'Cart already updated for this message.',
                    ], $formatted);
                }

                $firstAlloc = $dist['allocations'][0] ?? null;
                $matchingCartItem = $cart->items->first(function ($ci) use ($menuItem, $firstAlloc) {
                    return $ci->menu_item_id === $menuItem->id
                        && (! $firstAlloc || $ci->variant_id === (string) $firstAlloc['variant']->id);
                });

                if ($hasAmbiguousAddons) {
                    $addonNames = ! empty($resolvedAddOnNames) ? implode(', ', $resolvedAddOnNames) : 'add-ons';
                    $candidateLines = collect($dist['allocations'])->map(fn ($a) => "{$a['quantity']} {$a['variant']->name}")->implode(' aur ');

                    return array_merge([
                        'success' => true,
                        'clarification_required' => true,
                        'addon_clarification_required' => true,
                        'message' => implode(' aur ', $addedSummary)." {$menuItem->name} note kar liya gaya hai, lekin add-ons ki allocation batayein: AMBIGUOUS_ADDON_TARGET: {$addonNames} ko {$candidateLines} ke darmiyan kaise divide karna hai? Barah-e-karam batayein.",
                        'added_item' => [
                            'cart_item_id' => (string) ($matchingCartItem?->id ?? ''),
                            'menu_item_id' => (string) $menuItem->id,
                            'name' => (string) $menuItem->name,
                            'variant' => $firstAlloc ? $firstAlloc['variant']->name : null,
                            'add_ons' => [],
                            'quantity' => $firstAlloc ? (int) $firstAlloc['quantity'] : $requestedQuantity,
                            'unit_price' => (float) ($matchingCartItem?->unit_price ?? $menuItem->price),
                        ],
                        'items_added' => collect($dist['allocations'])->map(fn ($a) => [
                            'variant_id' => (string) $a['variant']->id,
                            'variant_name' => $a['variant']->name,
                            'quantity' => (int) $a['quantity'],
                        ])->values()->all(),
                    ], $formatted);
                }

                return array_merge([
                    'success' => true,
                    'added_item' => [
                        'cart_item_id' => (string) ($matchingCartItem?->id ?? ''),
                        'menu_item_id' => (string) $menuItem->id,
                        'name' => (string) $menuItem->name,
                        'variant' => $firstAlloc ? $firstAlloc['variant']->name : null,
                        'add_ons' => $resolvedAddOnNames,
                        'quantity' => $firstAlloc ? (int) $firstAlloc['quantity'] : $requestedQuantity,
                        'unit_price' => (float) ($matchingCartItem?->unit_price ?? $menuItem->price),
                    ],
                    'items_added' => collect($dist['allocations'])->map(fn ($a) => [
                        'variant_id' => (string) $a['variant']->id,
                        'variant_name' => $a['variant']->name,
                        'quantity' => (int) $a['quantity'],
                    ])->values()->all(),
                    'message' => implode(' aur ', $addedSummary)." {$menuItem->name} note kar liya gaya hai!",
                ], $formatted);
            }

            if ($dist && $dist['status'] === 'partial') {
                if ($conversation) {
                    $this->grounder->updatePendingVariantPartialAllocations(
                        $conversation,
                        $menuItem,
                        $requestedQuantity,
                        $dist['allocated'],
                        $instructions
                    );
                }

                $variantOptions = $availableVariants->map(function ($v) use ($menuItem) {
                    $price = $v->price_override !== null ? (float) $v->price_override : (float) $menuItem->price;

                    return [
                        'variant_id' => (string) $v->id,
                        'name' => $v->name,
                        'price' => $price,
                    ];
                })->values()->all();

                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => 'PARTIAL_VARIANT_SELECTION',
                    'message' => $dist['message'],
                    'menu_item_id' => (string) $menuItem->id,
                    'item_name' => (string) $menuItem->name,
                    'remaining_quantity' => $dist['remaining_quantity'],
                    'available_variants' => $variantOptions,
                ];
            }

            if ($dist && $dist['status'] === 'exceeded') {
                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => 'VARIANT_ALLOCATION_EXCEEDED',
                    'message' => $dist['message'],
                    'menu_item_id' => (string) $menuItem->id,
                    'item_name' => (string) $menuItem->name,
                    'requested_quantity' => $dist['requested_quantity'],
                    'allocated_quantity' => $dist['allocated_quantity'],
                ];
            }

            // Fallback to standard resolveGroundedVariant
            $grounded = $this->grounder->resolveGroundedVariant($menuItem, $customerText, $conversation, $rawVariantId);

            if (! $grounded) {
                // Customer has NOT chosen a variant. Save pending clarification and halt mutation!
                if ($conversation) {
                    $this->grounder->storePendingVariantClarification($conversation, $menuItem, $quantity, $instructions, $customerText);
                }

                $variantOptions = $availableVariants->map(function ($v) use ($menuItem) {
                    $price = $v->price_override !== null ? (float) $v->price_override : (float) $menuItem->price;

                    return [
                        'variant_id' => (string) $v->id,
                        'name' => $v->name,
                        'price' => $price,
                    ];
                })->values()->all();

                $variantNames = $availableVariants->pluck('name')->implode(', ');

                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => 'VARIANT_SELECTION_REQUIRED',
                    'message' => "'{$menuItem->name}' has multiple sizes/variants ({$variantNames}). Please ask customer which variant they prefer before adding to cart. (Quantity: {$quantity}).",
                    'menu_item_id' => (string) $menuItem->id,
                    'item_name' => (string) $menuItem->name,
                    'quantity' => $quantity,
                    'available_variants' => $variantOptions,
                ];
            }

            // Customer choice is grounded
            $resolvedVariant = $grounded['variant'];
            $resolvedVariantId = (string) $resolvedVariant->id;
            $resolvedVariantName = $resolvedVariant->name;

            // Preserve quantity if saved in pending clarification
            if (! empty($grounded['preserved_quantity']) && $quantity === 1) {
                $quantity = $grounded['preserved_quantity'];
            }
        } elseif (! empty($rawVariantId)) {
            $matchedVariant = $availableVariants->firstWhere('id', $rawVariantId)
                ?? $availableVariants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($rawVariantId));
            if ($matchedVariant) {
                $resolvedVariantId = (string) $matchedVariant->id;
                $resolvedVariantName = $matchedVariant->name;
            }
        }

        try {
            $cartResult = DB::transaction(function () use ($businessId, $conversationId, $menuItem, $quantity, $resolvedVariantId, $resolvedAddOnIds, $instructions, $incomingMessageId) {
                $lockedConv = Conversation::where('id', $conversationId)->lockForUpdate()->first();
                if ($lockedConv && ! empty($incomingMessageId)) {
                    $committed = $lockedConv->metadata['committed_cart_batches'] ?? [];
                    if (in_array((string) $incomingMessageId, $committed, true)) {
                        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);

                        return [
                            'cart' => $cart,
                            'is_replay' => true,
                        ];
                    }
                }

                $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
                $cart = $this->cartService->addItem($cart, (string) $menuItem->id, $quantity, $resolvedVariantId, $resolvedAddOnIds, $instructions);

                if ($lockedConv) {
                    $metadata = $lockedConv->metadata ?? [];
                    unset($metadata['pending_clarification']);
                    if (! empty($incomingMessageId)) {
                        $committed = $metadata['committed_cart_batches'] ?? [];
                        $committed[] = (string) $incomingMessageId;
                        $metadata['committed_cart_batches'] = array_values(array_unique($committed));
                    }
                    $lockedConv->metadata = $metadata;
                    $lockedConv->save();
                }

                return [
                    'cart' => $cart,
                    'is_replay' => false,
                ];
            });

            if ($conversation) {
                $this->grounder->clearPendingClarification($conversation);
            }

            $cart = $cartResult['cart']->fresh(['items.menuItem', 'items.variant']);
            $formatted = $this->cartService->formatForAi($cart);

            if (! empty($cartResult['is_replay'])) {
                return array_merge([
                    'success' => true,
                    'idempotent_replay' => true,
                    'message' => 'Cart already updated for this message.',
                ], $formatted);
            }

            $newCartItem = $cart->items->first(function ($ci) use ($menuItem, $resolvedVariantId) {
                return $ci->menu_item_id === $menuItem->id && $ci->variant_id === $resolvedVariantId;
            });

            return array_merge([
                'success' => true,
                'added_item' => [
                    'cart_item_id' => (string) ($newCartItem?->id ?? ''),
                    'menu_item_id' => (string) $menuItem->id,
                    'name' => (string) $menuItem->name,
                    'variant' => $resolvedVariantName,
                    'add_ons' => $resolvedAddOnNames,
                    'quantity' => $quantity,
                    'unit_price' => (float) ($newCartItem?->unit_price ?? $menuItem->price),
                ],
            ], $formatted);
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Safely derive requested add-on quantity from customer text when not explicitly provided in structured payload.
     */
    protected function deriveAddonQuantityFromText(string $addonName, ?string $customerText): ?int
    {
        if (empty($customerText)) {
            return null;
        }

        $clean = mb_strtolower($customerText);
        $escaped = preg_quote(mb_strtolower($addonName), '/');
        $firstWord = mb_strtolower(explode(' ', trim($addonName))[0]);
        $wordEscaped = preg_quote($firstWord, '/');

        // Pattern 1: Number before name, e.g. "2 dip sauce", "2x dip sauce", "2 dip"
        if (preg_match('/(?:^|[^\d\w])(\d+)\s*(?:x\s*)?(?:'.$escaped.'|'.$wordEscaped.')(?:$|[^\d\w])/iu', $clean, $m)) {
            return (int) $m[1];
        }

        // Pattern 2: Number after name, e.g. "dip sauce 2", "dip 2"
        if (preg_match('/(?:'.$escaped.'|'.$wordEscaped.')\s*(?:x\s*)?(\d+)(?:$|[^\d\w])/iu', $clean, $m)) {
            return (int) $m[1];
        }

        // Pattern 3: Urdu / English word numerals
        $wordsMap = [
            'ek' => 1, 'ik' => 1, 'one' => 1,
            'do' => 2, 'two' => 2,
            'teen' => 3, 'tin' => 3, 'three' => 3,
            'char' => 4, 'chaar' => 4, 'four' => 4,
            'paanch' => 5, 'panch' => 5, 'five' => 5,
            'chhe' => 6, 'che' => 6, 'six' => 6,
        ];
        foreach ($wordsMap as $wordNum => $val) {
            if (preg_match('/(?:^|[^\w])'.$wordNum.'\s*(?:'.$escaped.'|'.$wordEscaped.')(?:$|[^\w])/iu', $clean)) {
                return $val;
            }
        }

        return null;
    }

    private function isSegmentVariantOrAddon(string $segment, MenuItem $item, ?Conversation $conversation = null): bool
    {
        $clean = mb_strtolower(trim($segment));
        if ($clean === '') {
            return true;
        }

        // 1. Check if segment matches any variant of the item
        if ($item->variants && $item->variants->isNotEmpty()) {
            if ($this->grounder->resolveGroundedVariant($item, $segment, $conversation) !== null) {
                return true;
            }
            foreach ($item->variants as $variant) {
                $vName = mb_strtolower(trim($variant->name));
                if (! empty($vName) && (str_contains($clean, $vName) || str_contains($vName, $clean))) {
                    return true;
                }
            }
            if (preg_match('/\b(?:l|j|s|m|large|jumbo|small|medium|regular)\b/iu', $clean)) {
                return true;
            }
        }

        // 2. Check if segment matches any add-on of the item
        if ($item->addOns && $item->addOns->isNotEmpty()) {
            foreach ($item->addOns as $addOn) {
                $otherNames = $item->addOns->where('id', '!=', $addOn->id)->pluck('name')->all();
                if ($this->grounder->textMatchesAddon($segment, $addOn->name, $otherNames)) {
                    return true;
                }
                $aName = mb_strtolower(trim($addOn->name));
                if (! empty($aName) && (str_contains($clean, $aName) || str_contains($aName, $clean))) {
                    return true;
                }
            }
            if (preg_match('/\b(?:dip|sauce|mayo|cheese|extra)\b/iu', $clean)) {
                return true;
            }
        }

        return false;
    }
}
