<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;

class SetDeliveryAddressTool implements AiToolInterface
{
    public function __construct(
        private readonly RestaurantCartService $cartService,
        private readonly DeliveryAddressGrounder $addressGrounder = new DeliveryAddressGrounder
    ) {}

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
        $proposedAddress = trim((string) ($args['delivery_address'] ?? ''));

        if (! $businessId || ! $conversationId || $proposedAddress === '') {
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

            $customerText = $context['incoming_text'] ?? null;
            $serverAuth = ($context['server_auth_context'] ?? null) instanceof ServerIssuedAuthorizationContext
                ? $context['server_auth_context']
                : null;

            $grounding = $this->addressGrounder->ground(
                $cart->conversation,
                $cart->customer,
                $proposedAddress,
                $customerText,
                $serverAuth,
                $cart
            );

            if (! $grounding['grounded']) {
                return [
                    'success' => false,
                    'error' => 'DELIVERY_ADDRESS_NOT_GROUNDED',
                    'message' => 'Delivery address could not be grounded against customer text or saved address selection.',
                ];
            }

            $groundedAddress = $grounding['address'];
            $source = $grounding['source'];

            // Check actual configured delivery areas before saving address
            $quote = app(\App\Services\DeliveryZoneService::class)->quote($business, $groundedAddress);
            if (! ($quote['is_eligible'] ?? false)) {
                $candidateZones = $quote['candidate_zones'] ?? [];
                if (empty($candidateZones) && ! empty($business->metadata['delivery_zones'])) {
                    $candidateZones = array_column($business->metadata['delivery_zones'], 'name');
                }
                $zonesMsg = ! empty($candidateZones) ? ' Hamari delivery sirf in areas mein dastiyab hai: ' . implode(', ', $candidateZones) . '.' : '';

                return [
                    'success' => false,
                    'error' => 'OUT_OF_DELIVERY_ZONE',
                    'message' => 'Maazrat, yeh address hamare delivery area se bahar hai.' . $zonesMsg,
                    'delivery_quote' => $quote,
                ];
            }

            if ($cart->customer && in_array($source, [DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT, DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED], true)) {
                $cart->customer->update(['delivery_address' => $groundedAddress]);
            }

            if ($cart->conversation) {
                $this->addressGrounder->persistWorkflowAddress(
                    $cart->conversation,
                    $groundedAddress,
                    $source,
                    (string) $cart->id,
                    $grounding['source_message_id'] ?? ($context['incoming_message_id'] ?? null),
                    $grounding['original_source'] ?? null,
                    $grounding['source_text'] ?? $customerText
                );
            }

            $cart = $this->cartService->recalculateTotals($cart, $groundedAddress);

            return array_merge([
                'success' => true,
                'action' => 'set_delivery_address',
                'delivery_address_source' => $source,
            ], $this->cartService->formatForAi($cart));
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}
