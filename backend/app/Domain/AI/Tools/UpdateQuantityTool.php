<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\CartItem;

class UpdateQuantityTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService,
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder
    ) {}

    public function getName(): string
    {
        return 'Update_Quantity';
    }

    public function getDescription(): string
    {
        return 'Update the quantity of an item in the active cart. Set quantity to 0 only when the customer clearly requests removal; then provide removal_evidence quoted exactly from their message.';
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
                'quantity' => [
                    'type' => 'INTEGER',
                    'description' => 'New target quantity (0 removes the item).',
                ],
                'removal_evidence' => [
                    'type' => 'STRING',
                    'description' => 'For quantity 0, an exact span of the current customer message expressing their removal request.',
                ],
            ],
            'required' => ['cart_item_id', 'quantity'],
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

        $rawItemId = trim((string) ($args['cart_item_id'] ?? ''));
        if (empty($rawItemId)) {
            return ['success' => false, 'error' => 'cart_item_id is required to update quantity.'];
        }

        $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
        $cart->loadMissing('items');

        // Strictly resolve by authoritative CartItem.id
        $cartItem = $cart->items->firstWhere('id', $rawItemId);

        if (! $cartItem) {
            return [
                'success' => false,
                'error' => "Cart item '{$rawItemId}' is not in the active cart. You must provide the actual cart_item_id (use Get_Cart first if unknown).",
            ];
        }

        $customerText = $context['incoming_text'] ?? null;
        $proposedQuantity = (int) ($args['quantity'] ?? 1);

        if ($customerText !== null && $cart->items->count() > 1) {
            $cleanText = mb_strtolower(trim($customerText));
            $targetName = mb_strtolower(trim((string) $cartItem->item_name_snapshot));
            $targetTokens = array_filter(preg_split('/\s+/', $targetName), fn ($w) => mb_strlen($w) >= 3);

            $isTargetMentioned = str_contains($cleanText, $targetName);
            if (! $isTargetMentioned) {
                foreach ($targetTokens as $token) {
                    if (preg_match('/\b'.preg_quote($token, '/').'\b/iu', $cleanText)) {
                        $isTargetMentioned = true;
                        break;
                    }
                }
            }

            if (! $isTargetMentioned) {
                return [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => 'ITEM_CLARIFICATION_REQUIRED',
                    'message' => 'Multiple items are in your cart. Please specify which item you would like to update.',
                ];
            }
        }

        try {
            $quantity = $this->grounder->resolveGroundedUpdateQuantity(
                $customerText,
                $cartItem->item_name_snapshot,
                $proposedQuantity,
                $cartItem->quantity,
                isset($args['removal_evidence']) ? (string) $args['removal_evidence'] : null
            );
        } catch (\InvalidArgumentException $e) {
            return [
                'success' => false,
                'error' => 'QUANTITY_GROUNDING_FAILED',
                'message' => $e->getMessage(),
            ];
        }

        try {
            $cart = $this->cartService->updateQuantity($cart, (string) $cartItem->id, $quantity);
            $formatted = $this->cartService->formatForAi($cart);

            return array_merge([
                'success' => true,
                'updated_item' => [
                    'id' => (string) $cartItem->id,
                    'name' => (string) $cartItem->item_name_snapshot,
                    'new_quantity' => max(0, $quantity),
                ],
            ], $formatted);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
