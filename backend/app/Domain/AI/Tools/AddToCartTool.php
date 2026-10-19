<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use Illuminate\Support\Carbon;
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
        return 'Add customer-selected catalog items to the active cart. Decide intent from the conversation; do not call for questions, recommendations, or rejection. Use canonical IDs from Search_Catalog. For a multi-item request, provide batch_items with every selected item, quantity, and variant so the server can validate and commit the batch atomically.';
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
                'batch_items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'item_id' => ['type' => 'STRING'],
                            'deal_id' => ['type' => 'STRING'],
                            'quantity' => ['type' => 'INTEGER'],
                            'variant_id' => ['type' => 'STRING'],
                        ],
                    ],
                    'description' => 'For a multi-item request, list every item or deal you decided to add, using canonical catalog IDs and customer-grounded quantities and variants. Omit items the customer rejected. The server validates the complete batch atomically.',
                ],
                'excluded_segments' => [
                    'type' => 'ARRAY',
                    'items' => ['type' => 'STRING'],
                    'description' => 'Exact customer-text segments that are not new cart additions, such as a rejected item, an item being removed, or an unrelated request. Never exclude an item the customer selected.',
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

        $pendingProposal = $conversation ? $this->grounder->peekPendingClarification($conversation) : null;
        if (($pendingProposal['type'] ?? null) === 'item_proposal' && ($pendingProposal['_validity'] ?? null) === 'active') {
            $proposalAuthority = $context['proposal_accept_authorization'] ?? null;
            if (! ($proposalAuthority instanceof ServerIssuedAuthorizationContext
                && $proposalAuthority->verify($businessId, $conversationId, ServerIssuedAuthorizationContext::OP_ITEM_PROPOSAL_ACCEPT))) {
                return [
                    'success' => false,
                    'error' => 'ACTIVE_ITEM_PROPOSAL_REQUIRES_RESOLUTION',
                    'message' => 'Use Resolve_Item_Proposal to accept or decline the active proposal before changing the cart.',
                ];
            }
        }

        if ($customerText === null && ! $isTrustedProgrammatic) {
            return [
                'success' => false,
                'error' => 'CUSTOMER_GROUNDING_CONTEXT_REQUIRED',
                'message' => 'Customer text or explicit trusted programmatic context is required for transactional operations.',
            ];
        }

        $rawItemId = trim((string) ($args['item_id'] ?? ''));
        if (Str::isUuid($rawItemId)) {
            $catalogItem = MenuItem::where('business_id', $businessId)->find($rawItemId);
            if ($catalogItem && ! $catalogItem->is_available) {
                return [
                    'success' => false,
                    'error' => 'ITEM_UNAVAILABLE',
                    'message' => "Menu item '{$catalogItem->name}' is currently sold out.",
                ];
            }
        }
        $instructions = isset($args['special_instructions']) ? trim((string) $args['special_instructions']) : null;
        $proposedQuantity = max((int) ($args['quantity'] ?? 1), 1);
        $actionIdentity = $this->actionIdentity($businessId, $conversationId, $incomingMessageId, [
            'item_id' => $rawItemId,
            'quantity' => $proposedQuantity,
            'variant_id' => $args['variant_id'] ?? null,
            'add_on_ids' => $args['add_on_ids'] ?? $args['add_ons'] ?? [],
            'special_instructions' => $instructions,
        ]);

        if ($conversation && $this->isActionReplay($conversation, $actionIdentity, $incomingMessageId)) {
            return $this->replayResult($businessId, $conversationId, $actionIdentity);
        }

        // In normal write mode, clear expired pending clarification from conversation
        if ($conversation) {
            $this->grounder->getPendingClarification($conversation);
        }

        // A deterministic pending-plan interceptor has already grounded this
        // canonical item. Do not re-parse the entire clarification message
        // (e.g. "fries aur pizza medium"), because that would turn sibling
        // details into a fresh all-or-nothing batch and discard the plan.
        if ($customerText !== null && ! $isTrustedProgrammatic) {
            // Check for multi-item order intent in customer text (only when customer text contains multiple items / segments)
            $excludedSegments = $args['excluded_segments'] ?? [];
            if (! is_array($excludedSegments) || count($excludedSegments) > 20) {
                return ['success' => false, 'error' => 'INVALID_EXCLUDED_SEGMENTS'];
            }
            $sourceSegments = array_map(
                static fn (string $span) => mb_strtolower(trim($span)),
                $this->grounder->splitCustomerTextIntoSegments($customerText)
            );
            foreach ($excludedSegments as $excluded) {
                if (! is_string($excluded) || trim($excluded) === ''
                    || ! in_array(mb_strtolower(trim($excluded)), $sourceSegments, true)) {
                    return ['success' => false, 'error' => 'INVALID_EXCLUDED_SEGMENTS'];
                }
            }
            $batchPlan = $this->grounder->parseMultiItemOrder($businessId, $customerText, $conversation, $excludedSegments);

            if (count($batchPlan['segments'] ?? []) > 1) {
                if ($batchPlan['status'] === 'has_unavailable') {
                    $unItem = $batchPlan['unavailable_item'];
                    $unName = $unItem->name ?? 'Requested item';

                    return [
                        'success' => false,
                        'error' => 'ITEM_UNAVAILABLE',
                        'message' => "Menu item '{$unName}' is currently sold out.",
                        'action_receipt' => $this->actionReceipt($actionIdentity, 'rejected', ['reason' => 'item_unavailable']),
                    ];
                }

                if ($batchPlan['status'] === 'has_variant_required') {
                    $vItem = $batchPlan['item'];
                    $vQty = $batchPlan['quantity'] ?? $proposedQuantity;
                    if ($conversation) {
                        $this->grounder->storePendingVariantClarification($conversation, $vItem, $vQty, $instructions, $customerText, $excludedSegments);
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
                        'action_receipt' => $this->actionReceipt($actionIdentity, 'needs_clarification', ['reason' => 'variant_selection_required']),
                    ];
                }

                if ($batchPlan['status'] === 'has_ambiguous') {
                    $candidateItems = collect($batchPlan['candidate_items'] ?? [])->map(fn ($i) => [
                        'id' => (string) $i->id,
                        'name' => $i->name,
                    ])->values()->all();

                    // The LLM may be attempting to add a different sibling from the
                    // same customer sentence.  Preserve the quantity from the
                    // ambiguous segment itself, never from that arbitrary tool call.
                    $ambiguousQuantity = max(1, (int) (collect($batchPlan['segments'] ?? [])
                        ->firstWhere('status', 'ambiguous')['quantity'] ?? $proposedQuantity));

                    if ($conversation) {
                        $this->grounder->storePendingItemClarification(
                            $conversation,
                            $batchPlan['candidate_items'] ?? [],
                            $ambiguousQuantity,
                            $batchPlan['segments'] ?? []
                        );
                    }

                    return [
                        'success' => false,
                        'clarification_required' => true,
                        'error' => 'ITEM_SELECTION_REQUIRED',
                        'candidate_items' => $candidateItems,
                        'quantity' => $ambiguousQuantity,
                        'message' => 'Multiple menu items match your request ('.collect($candidateItems)->pluck('name')->implode(', ').'). Please specify which item you prefer.',
                        'action_receipt' => $this->actionReceipt($actionIdentity, 'needs_clarification', ['reason' => 'item_selection_required']),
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
                            'action_receipt' => $this->actionReceipt($actionIdentity, 'rejected', [
                                'reason' => 'unmatched_items_in_batch',
                                'unresolved_lines' => array_values($unmatchedSegments),
                            ]),
                        ];
                    }
                }

                if ($batchPlan['status'] === 'all_resolved') {
                    if (count($batchPlan['items']) > 1
                        && ! $isTrustedProgrammatic
                        && ! $this->batchManifestMatches($args['batch_items'] ?? null, $batchPlan['items'], $rawItemId)) {
                        return [
                            'success' => false,
                            'error' => 'BATCH_SELECTION_REQUIRED',
                            'message' => 'Provide batch_items with every selected canonical item, quantity, and variant; no cart changes were made.',
                            'resolved_candidates' => collect($batchPlan['items'])->map(fn (array $item) => [
                                'item_id' => $item['item_id'] ?? null,
                                'deal_id' => $item['deal_id'] ?? null,
                                'quantity' => $item['quantity'] ?? 1,
                                'variant_id' => $item['variant_id'] ?? null,
                            ])->values()->all(),
                        ];
                    }
                    $actionIdentity = $this->actionIdentity($businessId, $conversationId, $incomingMessageId, [
                        'batch' => collect($batchPlan['items'])->map(fn (array $item) => [
                            'item_id' => $item['item_id'] ?? null, 'deal_id' => $item['deal_id'] ?? null,
                            'quantity' => $item['quantity'] ?? 1, 'variant_id' => $item['variant_id'] ?? null,
                            'add_on_ids' => $item['add_on_ids'] ?? [],
                        ])->all(),
                        'special_instructions' => $instructions,
                    ]);
                    // Atomic transactional execution of complete multi-item batch with row lock and concurrency-safe idempotency
                    try {
                        $cartResult = DB::transaction(function () use ($businessId, $conversationId, $batchPlan, $incomingMessageId, $actionIdentity, $instructions) {
                            $lockedConv = Conversation::where('id', $conversationId)->lockForUpdate()->first();
                            if ($lockedConv && $this->isActionReplay($lockedConv, $actionIdentity, $incomingMessageId)) {
                                    $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);

                                    return [
                                        'cart' => $cart,
                                        'is_replay' => true,
                                    ];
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
                                if (isset($metadata['pending_order_confirmation'])) {
                                    $metadata['pending_order_confirmation']['state'] = 'stale';
                                }
                                $metadata = $this->recordActionReceipt($metadata, $actionIdentity, $incomingMessageId);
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
                                'action_receipt' => $this->actionReceipt($actionIdentity, 'replayed'),
                            ], $formatted);
                        }

                        return array_merge([
                            'success' => true,
                            'items_added' => $batchPlan['items'],
                            'added_item' => [
                                'name' => $batchPlan['items'][0]['name'],
                                'quantity' => $batchPlan['items'][0]['quantity'],
                                'unit_price' => (float) $batchPlan['items'][0]['unit_price'],
                            ],
                            'message' => 'CART_UPDATED',
                            'action_receipt' => $this->actionReceipt($actionIdentity, 'applied', [
                                'requested_lines' => count($batchPlan['items']),
                            ]),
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
        $priorClarification = $pending;
        $preservedQty = null;
        if ($pending && in_array($pending['type'] ?? '', ['variant_selection', 'item_proposal'], true)
            && (string) ($pending['menu_item_id'] ?? '') === (string) $menuItem->id) {
            $preservedQty = (int) ($pending['quantity'] ?? 0);
        }
        if ($pending && ($pending['type'] ?? '') === 'item_selection'
            && in_array((string) $menuItem->id, (array) ($pending['candidate_item_ids'] ?? []), true)) {
            $preservedQty = (int) ($pending['quantity'] ?? 0);
        }

        if ($preservedQty === null && ($itemResolution['source'] ?? '') === 'pending_clarification' && ! empty($itemResolution['quantity'])) {
            $preservedQty = (int) $itemResolution['quantity'];
        }

        if ($isTrustedProgrammatic && $proposedQuantity > 0 && $preservedQty === null) {
            $preservedQty = $proposedQuantity;
        }

        $quantity = $this->grounder->resolveGroundedItemQuantity(
            $customerText,
            $menuItem->name,
            $groundedItemQuantity,
            true,
            $preservedQty,
            (array) ($menuItem->aliases ?? [])
        );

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

                $actionIdentity = $this->actionIdentity($businessId, $conversationId, $incomingMessageId, [
                    'item_id' => (string) $menuItem->id,
                    'allocations' => collect($dist['allocations'])->map(fn (array $allocation) => [
                        'variant_id' => (string) $allocation['variant']->id,
                        'quantity' => (int) $allocation['quantity'],
                    ])->all(),
                    'add_on_ids' => $resolvedAddOnIds,
                    'special_instructions' => $instructions,
                ]);

                $distResult = DB::transaction(function () use ($businessId, $conversationId, $menuItem, $dist, $resolvedAddOnIds, $hasAmbiguousAddons, $instructions, $incomingMessageId, $actionIdentity, $priorClarification) {
                    $lockedConv = Conversation::where('id', $conversationId)->lockForUpdate()->first();
                    if ($lockedConv && $this->isActionReplay($lockedConv, $actionIdentity, $incomingMessageId)) {
                            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);

                            return [
                                'cart' => $cart,
                                'is_replay' => true,
                            ];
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
                    }

                    $planResult = ['sibling_items_added' => [], 'next_variant_item' => null, 'unresolved_ambiguous' => null];
                    if ($lockedConv) {
                        $metadata = $lockedConv->metadata ?? [];
                        if (! $hasAmbiguousAddons) {
                            unset($metadata['pending_clarification']);
                        }
                        if (isset($metadata['pending_order_confirmation'])) {
                            $metadata['pending_order_confirmation']['state'] = 'stale';
                        }
                        $metadata = $this->recordActionReceipt($metadata, $actionIdentity, $incomingMessageId);
                        $lockedConv->metadata = $metadata;
                        $lockedConv->save();

                        if (! $hasAmbiguousAddons) {
                            $planResult = $this->resumePendingOrderPlan($lockedConv, $cart, $menuItem, $priorClarification);
                        }
                    }

                    return [
                        'cart' => $cart,
                        'is_replay' => false,
                        'plan_result' => $planResult,
                    ];
                });

                if ($conversation) {
                    $conversation->refresh();

                    if ($hasAmbiguousAddons) {
                        $meta = $conversation->metadata ?? [];
                        $meta['pending_clarification'] = [
                            'type' => 'addon_target_allocation',
                            'created_at' => now()->toIso8601String(),
                            'menu_item_id' => (string) $menuItem->id,
                            'requested_add_ons' => $resolvedAddOnEntities,
                            'add_ons' => array_column($resolvedAddOnEntities, 'id'),
                            'add_on' => $resolvedAddOnEntities[0]['name'] ?? null,
                            'quantity' => $resolvedAddOnEntities[0]['requested_quantity'] ?? 0,
                        ];
                        $conversation->metadata = $meta;
                        $conversation->save();
                    }
                }

                $cart = $distResult['cart']->fresh(['items.menuItem', 'items.variant']);
                $formatted = $this->cartService->formatForAi($cart);

                if (! empty($distResult['is_replay'])) {
                    return array_merge([
                        'success' => true,
                        'idempotent_replay' => true,
                        'message' => 'Cart already updated for this message.',
                        'action_receipt' => $this->actionReceipt($actionIdentity, 'replayed'),
                    ], $formatted);
                }

                $firstAlloc = $dist['allocations'][0] ?? null;
                $matchingCartItem = $cart->items->first(function ($ci) use ($menuItem, $firstAlloc) {
                    return $ci->menu_item_id === $menuItem->id
                        && (! $firstAlloc || $ci->variant_id === (string) $firstAlloc['variant']->id);
                });

                if ($hasAmbiguousAddons) {
                    return array_merge([
                        'success' => true,
                        'clarification_required' => true,
                        'addon_clarification_required' => true,
                        'message' => 'CART_UPDATED_ADDON_ALLOCATION_REQUIRED',
                        'pending_addon_allocation' => [
                            'add_on_names' => $resolvedAddOnNames,
                            'candidate_lines' => collect($dist['allocations'])->map(fn ($a) => [
                                'quantity' => (int) $a['quantity'],
                                'variant_name' => (string) $a['variant']->name,
                            ])->values()->all(),
                        ],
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
                        'action_receipt' => $this->actionReceipt($actionIdentity, 'applied_with_clarification'),
                    ], $formatted);
                }

                $siblingAdded = $distResult['plan_result']['sibling_items_added'] ?? [];
                $nextVariant = $distResult['plan_result']['next_variant_item'] ?? null;
                $unresolvedAmbiguous = $distResult['plan_result']['unresolved_ambiguous'] ?? null;

                $itemsAdded = collect($dist['allocations'])->map(fn ($a) => [
                    'variant_id' => (string) $a['variant']->id,
                    'variant_name' => $a['variant']->name,
                    'quantity' => (int) $a['quantity'],
                ])->values()->all();

                foreach ($siblingAdded as $sib) {
                    $itemsAdded[] = [
                        'menu_item_id' => $sib['menu_item_id'],
                        'name' => $sib['name'],
                        'variant' => null,
                        'quantity' => $sib['quantity'],
                        'unit_price' => $sib['unit_price'],
                    ];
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
                    'items_added' => $itemsAdded,
                    'sibling_items_added' => $siblingAdded,
                    'next_variant_item' => $nextVariant,
                    'unresolved_ambiguous' => $unresolvedAmbiguous,
                    'message' => 'CART_UPDATED',
                    'action_receipt' => $this->actionReceipt($actionIdentity, 'applied'),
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
                    'action_receipt' => $this->actionReceipt($actionIdentity, 'needs_clarification', ['reason' => 'partial_variant_selection']),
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
                    'action_receipt' => $this->actionReceipt($actionIdentity, 'rejected', ['reason' => 'variant_allocation_exceeded']),
                ];
            }

            // Fallback to standard resolveGroundedVariant
            if ($isTrustedProgrammatic && ! empty($rawVariantId)) {
                $targetVariant = $availableVariants->firstWhere('id', $rawVariantId)
                    ?? $availableVariants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($rawVariantId));
                $grounded = $targetVariant ? [
                    'variant' => $targetVariant,
                    'preserved_quantity' => $preservedQty ?? $proposedQuantity,
                    'source' => 'programmatic',
                ] : null;
            } else {
                $grounded = $this->grounder->resolveGroundedVariant($menuItem, $customerText, $conversation, $rawVariantId);
            }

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
                    'action_receipt' => $this->actionReceipt($actionIdentity, 'needs_clarification', ['reason' => 'variant_selection_required']),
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

        $actionIdentity = $this->actionIdentity($businessId, $conversationId, $incomingMessageId, [
            'item_id' => (string) $menuItem->id, 'quantity' => $quantity,
            'variant_id' => $resolvedVariantId, 'add_on_ids' => $resolvedAddOnIds,
            'special_instructions' => $instructions,
        ]);

        try {
            $cartResult = DB::transaction(function () use ($businessId, $conversationId, $menuItem, $quantity, $resolvedVariantId, $resolvedAddOnIds, $instructions, $incomingMessageId, $actionIdentity, $priorClarification) {
                $lockedConv = Conversation::where('id', $conversationId)->lockForUpdate()->first();
                if ($lockedConv && $this->isActionReplay($lockedConv, $actionIdentity, $incomingMessageId)) {
                        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);

                        return [
                            'cart' => $cart,
                            'is_replay' => true,
                        ];
                }

                $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
                $cart = $this->cartService->addItem($cart, (string) $menuItem->id, $quantity, $resolvedVariantId, $resolvedAddOnIds, $instructions);

                $planResult = ['sibling_items_added' => [], 'next_variant_item' => null, 'unresolved_ambiguous' => null];
                if ($lockedConv) {
                    $metadata = $lockedConv->metadata ?? [];
                    unset($metadata['pending_clarification']);
                    if (isset($metadata['pending_order_confirmation'])) {
                        $metadata['pending_order_confirmation']['state'] = 'stale';
                    }
                    $metadata = $this->recordActionReceipt($metadata, $actionIdentity, $incomingMessageId);
                    $lockedConv->metadata = $metadata;
                    $lockedConv->save();

                    $planResult = $this->resumePendingOrderPlan($lockedConv, $cart, $menuItem, $priorClarification);
                }

                return [
                    'cart' => $cart,
                    'is_replay' => false,
                    'plan_result' => $planResult,
                ];
            });

            $cart = $cartResult['cart']->fresh(['items.menuItem', 'items.variant']);
            $formatted = $this->cartService->formatForAi($cart);

            if (! empty($cartResult['is_replay'])) {
                return array_merge([
                    'success' => true,
                    'idempotent_replay' => true,
                    'message' => 'Cart already updated for this message.',
                    'action_receipt' => $this->actionReceipt($actionIdentity, 'replayed'),
                ], $formatted);
            }

            $newCartItem = $cart->items->first(function ($ci) use ($menuItem, $resolvedVariantId) {
                return $ci->menu_item_id === $menuItem->id && $ci->variant_id === $resolvedVariantId;
            });

            $siblingAdded = $cartResult['plan_result']['sibling_items_added'] ?? [];
            $nextVariant = $cartResult['plan_result']['next_variant_item'] ?? null;
            $unresolvedAmbiguous = $cartResult['plan_result']['unresolved_ambiguous'] ?? null;

            $itemsAdded = [
                [
                    'cart_item_id' => (string) ($newCartItem?->id ?? ''),
                    'menu_item_id' => (string) $menuItem->id,
                    'name' => (string) $menuItem->name,
                    'variant' => $resolvedVariantName,
                    'quantity' => $quantity,
                    'unit_price' => (float) ($newCartItem?->unit_price ?? $menuItem->price),
                ],
            ];
            foreach ($siblingAdded as $sib) {
                $itemsAdded[] = [
                    'menu_item_id' => $sib['menu_item_id'],
                    'name' => $sib['name'],
                    'variant' => null,
                    'quantity' => $sib['quantity'],
                    'unit_price' => $sib['unit_price'],
                ];
            }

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
                'items_added' => $itemsAdded,
                'sibling_items_added' => $siblingAdded,
                'next_variant_item' => $nextVariant,
                'unresolved_ambiguous' => $unresolvedAmbiguous,
                'action_receipt' => $this->actionReceipt($actionIdentity, 'applied'),
            ], $formatted);
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Resume pending multi-item plan sibling intents after an item/variant is committed.
     *
     * @return array{
     *     sibling_items_added: array<int, array{menu_item_id: string, name: string, quantity: int, unit_price: float}>,
     *     next_variant_item: ?MenuItem,
     *     unresolved_ambiguous: ?array
     * }
     */
    protected function resumePendingOrderPlan(
        Conversation $lockedConv,
        Cart &$cart,
        MenuItem $committedItem,
        ?array $priorClarification = null
    ): array {
        $metadata = $lockedConv->metadata ?? [];
        $plan = $metadata['pending_order_plan'] ?? null;
        $planCreatedAt = null;
        if (is_array($plan) && ! empty($plan['created_at'])) {
            try {
                $planCreatedAt = Carbon::parse($plan['created_at']);
            } catch (\Throwable) {
                $planCreatedAt = null;
            }
        }

        $isActivePlan = $planCreatedAt?->greaterThanOrEqualTo(now()->subMinutes(CustomerChoiceGrounder::PENDING_CLARIFICATION_TTL_MINUTES)) ?? false;
        $planIntents = is_array($plan['intents'] ?? null) ? $plan['intents'] : [];
        if (! $isActivePlan || empty($planIntents)) {
            return [
                'sibling_items_added' => [],
                'next_variant_item' => null,
                'unresolved_ambiguous' => null,
            ];
        }

        $isPlanParentClarification = is_array($priorClarification)
            && (
                (string) ($priorClarification['menu_item_id'] ?? '') === (string) $committedItem->id
                || in_array((string) $committedItem->id, (array) ($priorClarification['candidate_item_ids'] ?? []), true)
            );

        $isPlanForCommittedItem = $isPlanParentClarification || collect($planIntents)->contains(
            fn ($intent) => in_array($intent['state'] ?? '', ['awaiting_variant', 'ambiguous'], true)
                && ((string) ($intent['menu_item_id'] ?? '') === (string) $committedItem->id
                    || in_array((string) $committedItem->id, array_column($intent['candidate_items'] ?? [], 'id'), true))
        );

        if (! $isPlanForCommittedItem) {
            return [
                'sibling_items_added' => [],
                'next_variant_item' => null,
                'unresolved_ambiguous' => null,
            ];
        }

        $remainingIntents = [];
        $unresolvedAmbiguous = null;
        $siblingItemsAdded = [];

        foreach ($planIntents as $intent) {
            if (($intent['state'] ?? '') === 'ambiguous') {
                $candidateIds = array_column($intent['candidate_items'] ?? [], 'id');
                if (in_array((string) $committedItem->id, $candidateIds, true)) {
                    continue;
                }
                $remainingIntents[] = $intent;
                if ($unresolvedAmbiguous === null) {
                    $unresolvedAmbiguous = $intent;
                }
                continue;
            }

            if (($intent['state'] ?? '') === 'awaiting_variant' || ! empty($intent['requires_variant'])) {
                if ((string) ($intent['menu_item_id'] ?? '') !== (string) $committedItem->id) {
                    $remainingIntents[] = $intent;
                }
                continue;
            }

            if (($intent['state'] ?? '') !== 'pending') {
                continue;
            }

            $siblingItemId = (string) ($intent['menu_item_id'] ?? '');
            $siblingQuantity = (int) ($intent['quantity'] ?? 0);
            $siblingItem = Str::isUuid($siblingItemId)
                ? MenuItem::where('business_id', $lockedConv->business_id)
                    ->whereKey($siblingItemId)
                    ->where('is_available', true)
                    ->first()
                : null;

            if (! $siblingItem || $siblingQuantity < 1) {
                continue;
            }

            $cart = $this->cartService->addItem($cart, (string) $siblingItem->id, $siblingQuantity);
            $siblingItemsAdded[] = [
                'menu_item_id' => (string) $siblingItem->id,
                'name' => (string) $siblingItem->name,
                'quantity' => $siblingQuantity,
                'unit_price' => (float) $siblingItem->price,
            ];
        }

        if (! empty($remainingIntents)) {
            $metadata['pending_order_plan'] = [
                'created_at' => $plan['created_at'] ?? now()->toIso8601String(),
                'intents' => $remainingIntents,
            ];
        } else {
            unset($metadata['pending_order_plan']);
        }

        $lockedConv->metadata = $metadata;
        $lockedConv->save();

        $nextVariantItem = null;
        if ($unresolvedAmbiguous !== null) {
            $candidateItems = $unresolvedAmbiguous['candidate_items'] ?? [];
            $candidateIds = array_column($candidateItems, 'id');
            $candidateModels = MenuItem::where('business_id', $lockedConv->business_id)
                ->whereIn('id', $candidateIds)
                ->get();
            $this->grounder->storePendingItemClarification(
                $lockedConv,
                $candidateModels,
                (int) ($unresolvedAmbiguous['quantity'] ?? 1)
            );
            $metadata = $lockedConv->fresh()->metadata ?? $metadata;
        } else {
            $nextVariantIntent = collect($remainingIntents)->first(
                fn ($intent) => ($intent['state'] ?? '') === 'awaiting_variant'
                    || ! empty($intent['requires_variant'])
            );
            if (is_array($nextVariantIntent) && Str::isUuid((string) ($nextVariantIntent['menu_item_id'] ?? ''))) {
                $nextVariantItem = MenuItem::where('business_id', $lockedConv->business_id)
                    ->whereKey($nextVariantIntent['menu_item_id'])
                    ->where('is_available', true)
                    ->with('variants')
                    ->first();
                if ($nextVariantItem) {
                    $this->grounder->storePendingVariantClarification(
                        $lockedConv,
                        $nextVariantItem,
                        max(1, (int) ($nextVariantIntent['quantity'] ?? 1))
                    );
                    $metadata = $lockedConv->fresh()->metadata ?? $metadata;
                }
            }
        }

        $lockedConv->metadata = $metadata;
        $lockedConv->save();

        return [
            'sibling_items_added' => $siblingItemsAdded,
            'next_variant_item' => $nextVariantItem,
            'unresolved_ambiguous' => $unresolvedAmbiguous,
        ];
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

    private function actionIdentity(string $businessId, string $conversationId, mixed $incomingMessageId, array $line): ?string
    {
        if (empty($incomingMessageId)) {
            return null;
        }

        return hash('sha256', json_encode([
            'business_id' => $businessId,
            'conversation_id' => $conversationId,
            'incoming_message_id' => (string) $incomingMessageId,
            'action' => 'add_to_cart',
            'line' => $this->canonicalizeActionLine($line),
        ], JSON_THROW_ON_ERROR));
    }

    private function canonicalizeActionLine(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalizeActionLine($item);
            }
        }
        ksort($value);

        return $value;
    }

    private function actionReceipt(?string $actionIdentity, string $result, array $extra = []): array
    {
        return array_merge([
            'action_id' => $actionIdentity,
            'result' => $result,
        ], $extra);
    }

    private function isActionReplay(Conversation $conversation, ?string $actionIdentity, mixed $incomingMessageId): bool
    {
        $metadata = $conversation->metadata ?? [];
        if ($actionIdentity && isset(($metadata['committed_cart_actions'] ?? [])[$actionIdentity])) {
            return true;
        }

        // Rows written before line-scoped receipts retain their former replay
        // semantics. New writes set version two and never use this broad guard.
        return ($metadata['cart_action_receipt_version'] ?? null) !== 2
            && ! empty($incomingMessageId)
            && in_array((string) $incomingMessageId, $metadata['committed_cart_batches'] ?? [], true);
    }

    private function recordActionReceipt(array $metadata, ?string $actionIdentity, mixed $incomingMessageId): array
    {
        if (! $actionIdentity) {
            return $metadata;
        }

        $receipts = $metadata['committed_cart_actions'] ?? [];
        $receipts[$actionIdentity] = ['committed_at' => now()->toIso8601String()];
        if (count($receipts) > 100) {
            $receipts = array_slice($receipts, -100, null, true);
        }
        $metadata['committed_cart_actions'] = $receipts;
        $metadata['cart_action_receipt_version'] = 2;

        // Keep the legacy value observable for old integrations/tests, but the
        // version marker prevents it from suppressing distinct new actions.
        if (! empty($incomingMessageId)) {
            $legacy = $metadata['committed_cart_batches'] ?? [];
            $legacy[] = (string) $incomingMessageId;
            $metadata['committed_cart_batches'] = array_values(array_unique($legacy));
        }

        return $metadata;
    }

    private function replayResult(string $businessId, string $conversationId, ?string $actionIdentity = null): array
    {
        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);

        return array_merge([
            'success' => true,
            'idempotent_replay' => true,
            'message' => 'Cart already updated for this action.',
            'action_receipt' => $this->actionReceipt($actionIdentity, 'replayed'),
        ], $this->cartService->formatForAi($cart));
    }

    private function batchManifestMatches(mixed $manifest, array $resolvedItems, string $requestedItemId): bool
    {
        if (! is_array($manifest) || count($manifest) !== count($resolvedItems) || count($manifest) < 2) {
            return false;
        }

        $normalize = static function (array $line): ?string {
            if (! empty($line['deal_id']) && ! empty($line['item_id'])) {
                return null;
            }
            $isDeal = ! empty($line['deal_id']);
            $id = trim((string) ($isDeal ? $line['deal_id'] : ($line['item_id'] ?? '')));
            $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT);
            if ($id === '' || $quantity === false || $quantity < 1) {
                return null;
            }

            return ($isDeal ? 'deal' : 'item').'|'.$id.'|'.$quantity.'|'.trim((string) ($line['variant_id'] ?? ''));
        };

        $selected = [];
        foreach ($manifest as $line) {
            if (! is_array($line) || ($key = $normalize($line)) === null) {
                return false;
            }
            $selected[] = $key;
        }
        if ($requestedItemId !== '' && ! collect($manifest)->contains(fn (array $line) =>
            (string) ($line['item_id'] ?? $line['deal_id'] ?? '') === $requestedItemId)) {
            return false;
        }

        $resolved = [];
        foreach ($resolvedItems as $line) {
            $key = $normalize($line);
            if ($key === null) {
                return false;
            }
            $resolved[] = $key;
        }

        sort($selected);
        sort($resolved);

        return $selected === $resolved;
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
