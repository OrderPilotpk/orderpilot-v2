<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Exceptions\DealClarificationException;
use App\Domain\Restaurant\Services\RestaurantCartService;

class AddDealToCartTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService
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
                    'description' => 'The canonical deal ID (UUID) or deal name obtained from Browse_Catalog (e.g. "Special Family Deal", "Dream Deal 1").',
                ],
                'quantity' => [
                    'type' => 'INTEGER',
                    'description' => 'Quantity of the deal to add (minimum 1). Defaults to 1.',
                ],
                'selections' => [
                    'type' => 'OBJECT',
                    'description' => 'Optional customer choices or variants for items included in the deal (e.g. {"pizza_size": "Medium", "drink": "Coke"}).',
                ],
                'special_instructions' => [
                    'type' => 'STRING',
                    'description' => 'Optional customer notes or special preparation instructions.',
                ],
            ],
            'required' => ['deal_id'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (!$businessId || !$conversationId) {
            return ['error' => 'Missing business_id or conversation_id in tool context'];
        }

        $rawDealId = trim((string) ($args['deal_id'] ?? ''));
        if (empty($rawDealId)) {
            return ['error' => 'deal_id is required to add a deal to cart.'];
        }

        $quantity = max((int) ($args['quantity'] ?? 1), 1);
        $selections = isset($args['selections']) && is_array($args['selections']) ? $args['selections'] : [];
        $instructions = isset($args['special_instructions']) ? trim((string) $args['special_instructions']) : null;

        try {
            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
            $this->cartService->addDeal(
                $cart,
                $rawDealId,
                $quantity,
                $selections,
                $instructions
            );

            $formattedCart = $this->cartService->formatForAi($cart);

            return [
                'success' => true,
                'message' => "Added {$quantity}x deal to cart successfully.",
                'cart' => $formattedCart,
            ];
        } catch (DealClarificationException $e) {
            return $e->getClarificationData();
        } catch (\Throwable $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }
}
