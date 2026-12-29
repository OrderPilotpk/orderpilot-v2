<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\Restaurant\Exceptions\DealClarificationException;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\MenuDeal;

class AddDealToCartTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService,
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder
    ) {}

    public function getName(): string
    {
        return 'Add_Deal_To_Cart';
    }

    public function getDescription(): string
    {
        return 'Add a special combo deal or package offer from Browse_Catalog to the active cart. Always use this tool for deals, never Add_To_Cart.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'deal_id' => [
                    'type' => 'STRING',
                    'description' => 'The canonical deal_id (UUID or unique name) of the combo deal from Browse_Catalog.',
                ],
                'quantity' => [
                    'type' => 'INTEGER',
                    'description' => 'Quantity of the combo deal to add (must be grounded in customer request; default 1).',
                ],
                'selections' => [
                    'type' => 'ARRAY',
                    'description' => 'Required variant or option choices for items in the deal.',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'item_id' => ['type' => 'STRING'],
                            'variant_id' => ['type' => 'STRING'],
                        ],
                    ],
                ],
                'special_instructions' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer notes or special preparation instructions for the deal.',
                ],
            ],
            'required' => ['deal_id'],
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
                'error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE',
                'message' => 'Mutations are strictly prohibited in diagnostic read-only mode.',
            ];
        }

        $rawDealId = trim((string) ($args['deal_id'] ?? ''));
        $conversation = $conversationId ? Conversation::find($conversationId) : null;
        $customerText = $context['incoming_text'] ?? null;
        $isTrustedProgrammatic = ! empty($context['trusted_programmatic_context']) && $context['trusted_programmatic_context'] === true;

        if ($customerText === null && ! $isTrustedProgrammatic) {
            return [
                'success' => false,
                'error' => 'CUSTOMER_GROUNDING_CONTEXT_REQUIRED',
                'message' => 'Customer text or explicit trusted programmatic context is required for transactional operations.',
            ];
        }

        $proposedQuantity = max((int) ($args['quantity'] ?? 1), 1);

        if ($customerText !== null) {
            $dealResolution = $this->grounder->resolveGroundedDeal(
                $businessId,
                null,
                $customerText,
                $conversation,
                $proposedQuantity,
                $isTrustedProgrammatic
            );

            if ($dealResolution['status'] === 'unmatched') {
                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => $dealResolution['error'] ?? 'DEAL_GROUNDING_REQUIRED',
                    'message' => $dealResolution['message'] ?? 'No deal could be grounded from customer message. Please ask customer which deal they would like.',
                ];
            }

            if ($dealResolution['status'] === 'ambiguous') {
                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => $dealResolution['error'] ?? 'DEAL_SELECTION_REQUIRED',
                    'candidate_deals' => collect($dealResolution['candidate_deals'] ?? [])->map(fn ($d) => [
                        'id' => (string) $d->id,
                        'name' => $d->name,
                    ])->values()->all(),
                    'preserved_quantity' => $dealResolution['quantity'] ?? $proposedQuantity,
                    'message' => $dealResolution['message'] ?? 'Multiple deals match your request. Please specify which deal you prefer.',
                ];
            }

            $deal = $dealResolution['deal'];
            $quantity = $dealResolution['quantity'];
        } else {
            // Trusted programmatic direct execution
            $deal = null;
            if (! empty($rawDealId)) {
                if (\Illuminate\Support\Str::isUuid($rawDealId)) {
                    $deal = MenuDeal::where('business_id', $businessId)->with(['items.menuItem.variants'])->find($rawDealId);
                }
                if (! $deal) {
                    $deal = MenuDeal::where('business_id', $businessId)->with(['items.menuItem.variants'])
                        ->where(function ($q) use ($rawDealId) {
                            $q->where('name', 'like', "%{$rawDealId}%")
                                ->orWhere('description', 'like', "%{$rawDealId}%")
                                ->orWhere('ai_aliases', 'like', "%{$rawDealId}%");
                        })->first();
                }
            }

            if (! $deal && $conversation) {
                $peek = $this->grounder->peekPendingClarification($conversation);
                if ($peek && in_array($peek['type'] ?? '', ['deal_selection', 'deal_option_selection']) && ! empty($peek['deal_id']) && \Illuminate\Support\Str::isUuid($peek['deal_id'])) {
                    $deal = MenuDeal::where('business_id', $businessId)->with(['items.menuItem.variants'])->find($peek['deal_id']);
                }
            }

            if (! $deal) {
                if (empty($rawDealId)) {
                    return ['error' => 'deal_id is required to add a deal to cart.'];
                }

                return ['error' => "Deal '{$rawDealId}' not found in this restaurant."];
            }

            $quantity = $proposedQuantity;
        }

        if (! $deal->is_available) {
            return ['error' => "Deal '{$deal->name}' is currently unavailable."];
        }

        $deal = $dealResolution['deal'];
        $quantity = $dealResolution['quantity'];

        // 3. Deal option / variant choice grounding across multi-item bundled choices (Pass 1.5)
        $itemsRequiringChoice = [];
        foreach ($deal->items as $dealItem) {
            $mItem = $dealItem->menuItem;
            if ($mItem && $mItem->variants->count() > 1 && empty($dealItem->special_instructions)) {
                $itemsRequiringChoice[] = $mItem;
            }
        }

        $pending = $conversation ? $this->grounder->peekPendingClarification($conversation) : null;
        $isPendingDealOption = ($pending && ($pending['type'] ?? '') === 'deal_option_selection' && (string) ($pending['deal_id'] ?? '') === (string) $deal->id && ($pending['_validity'] ?? '') === 'active');
        $resolvedSelections = $isPendingDealOption ? ($pending['resolved_selections'] ?? []) : [];

        // Check programmatic selections if trusted programmatic
        if ($customerText === null && $isTrustedProgrammatic && ! empty($args['selections'])) {
            foreach ($itemsRequiringChoice as $mItem) {
                foreach ($args['selections'] as $val) {
                    $valStr = is_array($val) ? ($val['variant_id'] ?? $val['name'] ?? $val['choice'] ?? '') : (string) $val;
                    $matched = $mItem->variants->firstWhere('id', $valStr)
                        ?? $mItem->variants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($valStr));
                    if ($matched) {
                        $resolvedSelections[(string) $mItem->id] = (string) $matched->id;
                        break;
                    }
                }
            }
        }

        // Determine which items still need selection
        $unresolvedItems = [];
        foreach ($itemsRequiringChoice as $mItem) {
            if (! isset($resolvedSelections[(string) $mItem->id])) {
                $unresolvedItems[] = $mItem;
            }
        }

        if (! empty($unresolvedItems)) {
            // Determine target item to resolve this turn
            $targetItem = null;
            if ($isPendingDealOption && ! empty($pending['pending_menu_item_id'])) {
                $targetItem = collect($unresolvedItems)->firstWhere('id', $pending['pending_menu_item_id']);
            }
            if (! $targetItem) {
                $targetItem = $unresolvedItems[0];
            }

            // Try to resolve targetItem from customer text
            $chosenVariant = null;
            if (! empty($customerText)) {
                foreach ($targetItem->variants as $v) {
                    if ($this->grounder->textMatchesVariant($customerText, $v, $targetItem->variants)) {
                        $chosenVariant = $v;
                        break;
                    }
                }
            }

            if ($chosenVariant) {
                // Resolved the current target item!
                $resolvedSelections[(string) $targetItem->id] = (string) $chosenVariant->id;

                // Re-evaluate unresolved items
                $unresolvedItems = [];
                foreach ($itemsRequiringChoice as $mItem) {
                    if (! isset($resolvedSelections[(string) $mItem->id])) {
                        $unresolvedItems[] = $mItem;
                    }
                }
            }

            // If still unresolved items remain, ask next item!
            if (! empty($unresolvedItems)) {
                $nextTargetItem = $unresolvedItems[0];
                $remainingIds = collect($unresolvedItems)->slice(1)->pluck('id')->map(fn ($id) => (string) $id)->all();

                if ($conversation) {
                    $this->grounder->storePendingDealOptionClarification(
                        $conversation,
                        $deal,
                        $nextTargetItem,
                        $quantity,
                        $resolvedSelections,
                        $remainingIds
                    );
                }

                $variantOptions = $nextTargetItem->variants->map(fn ($v) => [
                    'variant_id' => (string) $v->id,
                    'name' => $v->name,
                ])->values()->all();
                $variantNames = $nextTargetItem->variants->pluck('name')->implode(', ');

                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => 'DEAL_OPTION_SELECTION_REQUIRED',
                    'deal_id' => (string) $deal->id,
                    'deal_name' => (string) $deal->name,
                    'menu_item_id' => (string) $nextTargetItem->id,
                    'target_item_id' => (string) $nextTargetItem->id,
                    'item_name' => (string) $nextTargetItem->name,
                    'available_choices' => $variantOptions,
                    'quantity' => $quantity,
                    'message' => "Deal '{$deal->name}' includes '{$nextTargetItem->name}' which requires choosing an option ({$variantNames}). Please ask customer which choice they prefer before adding to cart.",
                ];
            }
        }

        // All choices resolved! Clear pending clarification if present
        if ($conversation) {
            $this->grounder->clearPendingClarification($conversation);
        }

        $groundedSelections = [];
        if (! empty($deal->items)) {
            foreach ($deal->items as $dealItem) {
                $mItem = $dealItem->menuItem;
                if (! $mItem) {
                    continue;
                }
                if (isset($resolvedSelections[(string) $mItem->id])) {
                    $vId = $resolvedSelections[(string) $mItem->id];
                    $v = $mItem->variants ? $mItem->variants->firstWhere('id', $vId) : null;
                    $groundedSelections[] = [
                        'item_id' => (string) $mItem->id,
                        'variant_id' => $vId,
                        'variant_name' => $v?->name,
                    ];
                }
            }
        }

        if ($conversation) {
            $this->grounder->clearPendingClarification($conversation);
        }

        $instructions = isset($args['special_instructions']) ? trim((string) $args['special_instructions']) : null;

        try {
            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
            $this->cartService->addDeal(
                $cart,
                (string) $deal->id,
                $quantity,
                $groundedSelections,
                $instructions
            );

            $formattedCart = $this->cartService->formatForAi($cart);

            return array_merge([
                'success' => true,
                'message' => "Added {$quantity}x deal to cart successfully.",
                'cart' => $formattedCart,
            ], $formattedCart);
        } catch (DealClarificationException $e) {
            return $e->getClarificationData();
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }
}
