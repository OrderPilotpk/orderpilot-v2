<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\CartItem;

class RemoveFromCartTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService,
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder
    ) {}

    public function getName(): string
    {
        return 'Remove_From_Cart';
    }

    public function getDescription(): string
    {
        return 'Remove an item completely from the active cart only when the customer clearly requests it. Cite the exact customer message span in removal_evidence.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'cart_item_id' => [
                    'type' => 'STRING',
                    'description' => 'The authoritative cart_item_id (CartItem UUID) from Get_Cart or Add_To_Cart. Must NOT be the menu_item_id.',
                ],
                'removal_evidence' => [
                    'type' => 'STRING',
                    'description' => 'An exact span of the current customer message expressing their removal request.',
                ],
            ],
            'required' => ['cart_item_id'],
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

        $customerText = $context['incoming_text'] ?? null;

        if ($customerText !== null && ! $this->grounder->hasCustomerTextEvidence($customerText, isset($args['removal_evidence']) ? (string) $args['removal_evidence'] : null)) {
            return [
                'error' => 'CUSTOMER_REMOVAL_EVIDENCE_REQUIRED',
                'message' => 'Cite the exact customer text authorizing removal.',
            ];
        }

        $rawItemId = trim((string) ($args['cart_item_id'] ?? ''));
        if (empty($rawItemId)) {
            return ['error' => 'cart_item_id is required to remove an item.'];
        }

        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
        $cart->loadMissing('items');

        // Strictly resolve by authoritative CartItem.id
        $cartItem = $cart->items->firstWhere('id', $rawItemId);

        if (! $cartItem) {
            return [
                'error' => "Cart item '{$rawItemId}' was not found in the active cart. You must provide the actual cart_item_id (use Get_Cart first if unknown).",
            ];
        }

        try {
            $removedName = $cartItem->item_name_snapshot;
            $cart = $this->cartService->removeItem($cart, (string) $cartItem->id);
            $formatted = $this->cartService->formatForAi($cart);

            return array_merge([
                'success' => true,
                'removed_item' => [
                    'id' => (string) $cartItem->id,
                    'name' => (string) $removedName,
                ],
            ], $formatted);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
