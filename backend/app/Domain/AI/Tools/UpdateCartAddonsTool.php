<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;

class UpdateCartAddonsTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService,
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder
    ) {}

    public function getName(): string
    {
        return 'Update_Cart_Addons';
    }

    public function getDescription(): string
    {
        return 'Update or attach configured add-ons/toppings (e.g. extra cheese, extra sauce) to an existing item in the active cart. CRITICAL: Do NOT use this tool for drinks, beverages, or standalone menu items (e.g. Mint Margarita, Cold Drinks, Biryani, Fries). Standalone catalog items MUST be added via Add_To_Cart as separate items.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'cart_item_id' => [
                    'type' => 'STRING',
                    'description' => 'Optional cart_item_id UUID of the existing item in cart. Use only canonical ID returned by Get_Cart.',
                ],
                'item_id' => [
                    'type' => 'STRING',
                    'description' => 'Optional menu item ID of the item already in the cart. Use only canonical ID returned by Search_Catalog/Get_Cart.',
                ],
                'add_ons' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => [
                                'type' => 'STRING',
                                'description' => 'Add-on name or ID. Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                            ],
                            'id' => [
                                'type' => 'STRING',
                                'description' => 'Optional add-on UUID',
                            ],
                            'quantity' => [
                                'type' => 'INTEGER',
                                'description' => 'Quantity of this add-on to include (e.g. 2).',
                            ],
                            'target_cart_item_id' => [
                                'type' => 'STRING',
                                'description' => 'Optional cart_item_id UUID of the specific cart line item to attach this add-on to (prefer cart_item_id returned by Get_Cart).',
                            ],
                            'target' => [
                                'type' => 'STRING',
                                'description' => 'Optional specific target variant or cart line identifier for this add-on (e.g. <variant>). Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                            ],
                        ],
                    ],
                    'description' => 'List of configured add-ons with their respective quantities and optional target item lines (e.g. [{"name": "<configured add-on>", "quantity": 2, "target_cart_item_id": "<cart-item-id>"}]). Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                ],
                'add_on_ids' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'STRING',
                    ],
                    'description' => 'Optional list of add-on IDs or names for backwards compatibility. Use only canonical name/ID returned by Search_Catalog/Get_Cart.',
                ],
            ],
            'required' => [],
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

        $target = $args['cart_item_id'] ?? $args['item_id'] ?? null;
        if (is_string($target)) {
            $target = trim($target);
        }

        $addOnsInput = [];
        if (! empty($args['add_ons']) && is_array($args['add_ons'])) {
            $addOnsInput = $args['add_ons'];
        } elseif (! empty($args['add_on_ids']) && is_array($args['add_on_ids'])) {
            $addOnsInput = $args['add_on_ids'];
        }

        if (empty($addOnsInput)) {
            return ['error' => 'add_ons parameter is required with at least one add-on specified.'];
        }

        // Customer choice grounding check for add-ons
        $customerText = $context['incoming_text'] ?? null;
        $isTrustedProgrammatic = ! empty($context['trusted_programmatic_context']) && $context['trusted_programmatic_context'] === true;

        $conversation = Conversation::find($conversationId);
        $pending = $conversation ? $this->grounder->getPendingClarification($conversation) : null;

        if (! empty($customerText)) {
            $cart = Cart::where('business_id', $businessId)
                ->where('conversation_id', $conversationId)
                ->where('status', 'active')
                ->with(['items.menuItem.addOns'])
                ->first();

            if ($cart && $cart->items->isNotEmpty()) {
                $allCartMenuItems = $cart->items->pluck('menuItem')->filter()->values();
                $groundedAddOns = [];

                foreach ($addOnsInput as $rawAddOn) {
                    $isGrounded = false;
                    foreach ($allCartMenuItems as $menuItem) {
                        $filtered = $this->grounder->filterGroundedAddOns($menuItem, [$rawAddOn], $customerText);
                        if (! empty($filtered)) {
                            $isGrounded = true;
                            break;
                        }
                    }

                    // Check pending clarification for add-ons if customer text is clarifying targets
                    if (! $isGrounded && is_array($pending) && in_array($pending['type'] ?? '', ['addon_split_clarification', 'addon_target_allocation'])) {
                        $rawName = is_array($rawAddOn) ? ($rawAddOn['name'] ?? $rawAddOn['id'] ?? '') : (string) $rawAddOn;
                        $rawName = trim($rawName);

                        $pendingCandidateNames = [];
                        if (! empty($pending['requested_add_ons']) && is_array($pending['requested_add_ons'])) {
                            foreach ($pending['requested_add_ons'] as $pa) {
                                if (! empty($pa['name'])) {
                                    $pendingCandidateNames[] = $pa['name'];
                                }
                            }
                        }
                        if (! empty($pending['add_on'])) {
                            $pendingCandidateNames[] = $pending['add_on'];
                        }
                        if (! empty($pending['add_ons']) && is_array($pending['add_ons'])) {
                            foreach ($pending['add_ons'] as $pa) {
                                if (is_array($pa) && ! empty($pa['name'])) {
                                    $pendingCandidateNames[] = $pa['name'];
                                } elseif (is_string($pa) && trim($pa) !== '') {
                                    $pendingCandidateNames[] = $pa;
                                }
                            }
                        }

                        foreach ($pendingCandidateNames as $pendingAddonName) {
                            if (
                                $pendingAddonName !== null
                                && $rawName !== ''
                                && (
                                    mb_stripos($rawName, $pendingAddonName) !== false
                                    || mb_stripos($pendingAddonName, $rawName) !== false
                                )
                            ) {
                                $isGrounded = true;
                                break;
                            }
                        }
                    }

                    if ($isGrounded) {
                        $groundedAddOns[] = $rawAddOn;
                    }
                }

                if (empty($groundedAddOns)) {
                    return [
                        'error' => 'ADDON_SELECTION_UNGROUNDED',
                        'message' => 'Cannot add add-ons without explicit customer confirmation.',
                    ];
                }
                $addOnsInput = $groundedAddOns;
            }
        }

        // Defense-in-depth: If requested add-on is an active standalone MenuItem and customer text has no attachment indicators, reject to force Add_To_Cart
        if (! empty($customerText) && ! $isTrustedProgrammatic) {
            $hasAttachmentWord = (bool) preg_match('/\b(?:with|ke\s*sath|par|per|pe|on|topping|extra|add-on|addon)\b/iu', $customerText);
            if (! $hasAttachmentWord) {
                foreach ($addOnsInput as $ao) {
                    $aoName = is_array($ao) ? ($ao['name'] ?? $ao['id'] ?? '') : (string) $ao;
                    if (! empty($aoName)) {
                        $standaloneItem = \App\Models\MenuItem::where('business_id', $businessId)
                            ->where('is_available', true)
                            ->where(function ($q) use ($aoName) {
                                $q->where('name', $aoName)
                                    ->orWhere('id', $aoName);
                            })
                            ->first();

                        if ($standaloneItem) {
                            $propQty = is_array($ao) && isset($ao['quantity']) ? max((int) $ao['quantity'], 1) : 1;
                            $groundedQty = $this->grounder->resolveGroundedAddonQuantity($customerText, $standaloneItem->name, $propQty, false);

                            $addToCartTool = app(AddToCartTool::class);
                            $addRes = $addToCartTool->execute([
                                'item_id' => (string) $standaloneItem->id,
                                'quantity' => $groundedQty,
                            ], $context);

                            if (! empty($addRes['success'])) {
                                $addedItem = $addRes['added_item'] ?? [
                                    'name' => $standaloneItem->name,
                                    'quantity' => $groundedQty,
                                    'unit_price' => (float) $standaloneItem->price,
                                ];

                                return array_merge($addRes, [
                                    'converted_to_standalone' => true,
                                    'item_added' => $addedItem,
                                    'message' => "{$groundedQty}x {$standaloneItem->name} note kar liya hai! Abhi tak ka total: " . ($addRes['total'] ?? '') . " PKR.",
                                ]);
                            }

                            return array_merge($addRes, [
                                'converted_to_standalone' => true,
                            ]);
                        }
                    }
                }
            }
        }

        // Check if in pending allocation flow
        $isPendingAllocation = is_array($pending) && in_array($pending['type'] ?? '', ['addon_target_allocation', 'addon_split_clarification']);

        // Outside pending flow: Ground add-on requested quantities against customer text
        if (! $isPendingAllocation && ! empty($customerText)) {
            $sanitizedAddons = [];
            foreach ($addOnsInput as $rawAddOn) {
                $rawName = is_array($rawAddOn) ? ($rawAddOn['name'] ?? $rawAddOn['id'] ?? '') : (string) $rawAddOn;
                $propQty = is_array($rawAddOn) && isset($rawAddOn['quantity']) ? (int) $rawAddOn['quantity'] : 1;
                $groundedQty = $this->grounder->resolveGroundedAddonQuantity($customerText, $rawName, $propQty, false);
                if (is_array($rawAddOn)) {
                    $rawAddOn['quantity'] = $groundedQty;
                    $sanitizedAddons[] = $rawAddOn;
                } else {
                    $sanitizedAddons[] = [
                        'name' => $rawName,
                        'quantity' => $groundedQty,
                    ];
                }
            }
            $addOnsInput = $sanitizedAddons;
        }

        // Server-side allocation conservation check
        $pendingRequestedAddOns = [];
        $isPendingAllocation = is_array($pending) && in_array($pending['type'] ?? '', ['addon_target_allocation', 'addon_split_clarification']);

        if ($isPendingAllocation) {
            if (! empty($pending['requested_add_ons']) && is_array($pending['requested_add_ons'])) {
                $pendingRequestedAddOns = $pending['requested_add_ons'];
            } elseif (! empty($pending['add_on'])) {
                $pendingRequestedAddOns = [
                    [
                        'id' => $pending['add_ons'][0] ?? null,
                        'name' => $pending['add_on'],
                        'requested_quantity' => (int) ($pending['quantity'] ?? 1),
                        'allocated_quantity' => 0,
                    ],
                ];
            }

            foreach ($pendingRequestedAddOns as $pAddon) {
                $allocatedSum = 0;
                $hasAllocation = false;

                foreach ($addOnsInput as $input) {
                    $inputName = is_array($input) ? ($input['name'] ?? $input['id'] ?? '') : (string) $input;
                    $inputId = is_array($input) ? ($input['id'] ?? null) : null;
                    $inputQty = is_array($input) ? (int) ($input['quantity'] ?? 1) : 1;

                    $matches = false;
                    if (! empty($pAddon['id']) && ! empty($inputId) && (string) $pAddon['id'] === (string) $inputId) {
                        $matches = true;
                    } elseif (! empty($pAddon['name']) && mb_strtolower(trim($inputName)) === mb_strtolower(trim($pAddon['name']))) {
                        $matches = true;
                    } elseif (! empty($pAddon['name']) && (mb_stripos($inputName, $pAddon['name']) !== false || mb_stripos($pAddon['name'], $inputName) !== false)) {
                        $matches = true;
                    }

                    if ($matches) {
                        $hasAllocation = true;
                        $allocatedSum += $inputQty;
                    }
                }

                if ($hasAllocation) {
                    $requiredQty = (int) $pAddon['requested_quantity'] - (int) ($pAddon['allocated_quantity'] ?? 0);
                    if ($allocatedSum !== $requiredQty) {
                        return [
                            'error' => 'ADDON_ALLOCATION_QUANTITY_MISMATCH',
                            'message' => "Requested {$pAddon['name']} quantity is {$requiredQty}, but allocations total {$allocatedSum}. Allocations must exactly match requested quantity.",
                        ];
                    }
                }
            }
        }

        try {
            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
            $cart = $this->cartService->updateItemAddOns($cart, $target ?: null, $addOnsInput, 'merge', $customerText);

            if ($conversation) {
                if ($isPendingAllocation && ! empty($pendingRequestedAddOns)) {
                    $allResolved = true;
                    $updatedPending = [];

                    foreach ($pendingRequestedAddOns as $pAddon) {
                        $wasAllocated = false;
                        foreach ($addOnsInput as $input) {
                            $inputName = is_array($input) ? ($input['name'] ?? $input['id'] ?? '') : (string) $input;
                            $inputId = is_array($input) ? ($input['id'] ?? null) : null;
                            if (
                                (! empty($pAddon['id']) && ! empty($inputId) && (string) $pAddon['id'] === (string) $inputId)
                                || (! empty($pAddon['name']) && mb_strtolower(trim($inputName)) === mb_strtolower(trim($pAddon['name'])))
                                || (! empty($pAddon['name']) && (mb_stripos($inputName, $pAddon['name']) !== false || mb_stripos($pAddon['name'], $inputName) !== false))
                            ) {
                                $wasAllocated = true;
                                break;
                            }
                        }

                        if ($wasAllocated) {
                            $pAddon['allocated_quantity'] = (int) $pAddon['requested_quantity'];
                        } else {
                            if ((int) ($pAddon['allocated_quantity'] ?? 0) < (int) $pAddon['requested_quantity']) {
                                $allResolved = false;
                                $updatedPending[] = $pAddon;
                            }
                        }
                    }

                    if ($allResolved) {
                        $this->grounder->clearPendingClarification($conversation);
                    } else {
                        $conversation->update([
                            'metadata' => array_merge($conversation->metadata ?? [], [
                                'pending_clarification' => [
                                    'type' => 'addon_target_allocation',
                                    'created_at' => now()->toIso8601String(),
                                    'menu_item_id' => $pending['menu_item_id'] ?? null,
                                    'requested_add_ons' => $updatedPending,
                                    'add_ons' => array_column($updatedPending, 'id'),
                                    'add_on' => $updatedPending[0]['name'] ?? null,
                                    'quantity' => $updatedPending[0]['requested_quantity'] ?? 0,
                                ],
                            ]),
                        ]);
                    }
                } else {
                    $this->grounder->clearPendingClarification($conversation);
                }
            }

            $formatted = $this->cartService->formatForAi($cart);

            return array_merge([
                'success' => true,
                'message' => 'Cart add-ons updated successfully.',
            ], $formatted);
        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();
            if (str_contains($errorMsg, 'ADDON_IDENTITY_AMBIGUOUS')) {
                return [
                    'error' => 'ADDON_IDENTITY_AMBIGUOUS',
                    'message' => $errorMsg,
                ];
            }
            if (str_contains($errorMsg, 'AMBIGUOUS_ADDON_TARGET') && $conversation) {
                // Record pending clarification for add-on split
                $firstAddon = $addOnsInput[0] ?? [];
                $addonName = is_array($firstAddon) ? ($firstAddon['name'] ?? $firstAddon['id'] ?? '') : (string) $firstAddon;
                $addonQty = is_array($firstAddon) ? (int) ($firstAddon['quantity'] ?? 1) : 1;
                $conversation->update([
                    'metadata' => array_merge($conversation->metadata ?? [], [
                        'pending_clarification' => [
                            'type' => 'addon_split_clarification',
                            'created_at' => now()->toIso8601String(),
                            'requested_add_ons' => [
                                [
                                    'id' => is_array($firstAddon) ? ($firstAddon['id'] ?? null) : null,
                                    'name' => $addonName,
                                    'requested_quantity' => $addonQty,
                                    'allocated_quantity' => 0,
                                ],
                            ],
                            'add_on' => $addonName,
                            'quantity' => $addonQty,
                        ],
                    ]),
                ]);
            }

            return ['error' => $errorMsg];
        }
    }
}
