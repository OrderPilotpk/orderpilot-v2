<?php

namespace App\Domain\AI\Tools;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;

class SetDeliveryAddressTool implements AiToolInterface
{
    public function __construct(private readonly RestaurantCartService $cartService) {}

    public function getName(): string
    {
        return 'Set_Delivery_Address';
    }

    public function getDescription(): string
    {
        return 'Save a customer-provided delivery address or area and recalculate the authoritative delivery fee.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'delivery_address' => ['type' => 'STRING'],
            ],
            'required' => ['delivery_address'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;
        $address = trim((string) ($args['delivery_address'] ?? ''));

        if (! $businessId || ! $conversationId || $address === '') {
            return ['success' => false, 'error' => 'DELIVERY_ADDRESS_REQUIRED'];
        }
        if (! empty($context['diagnostic_read_only'])) {
            return ['success' => false, 'error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE'];
        }

        $business = Business::find($businessId);
        if (! $business) {
            return ['success' => false, 'error' => 'BUSINESS_NOT_FOUND'];
        }

        try {
            $this->cartService->assertMutationAllowed($business);
            $cart = $this->cartService->getOrCreateCart($businessId, $conversationId);
            $cart->loadMissing('customer', 'conversation');

            if ($cart->customer) {
                $cart->customer->update(['delivery_address' => $address]);
            }
            if ($cart->conversation) {
                $metadata = $cart->conversation->metadata ?? [];
                $metadata['delivery_address'] = $address;
                $cart->conversation->update(['metadata' => $metadata]);
            }

            $cart = $this->cartService->recalculateTotals($cart, $address);

            return array_merge(['success' => true, 'action' => 'set_delivery_address'], $this->cartService->formatForAi($cart));
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}
