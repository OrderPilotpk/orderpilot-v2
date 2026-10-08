<?php

namespace App\Domain\AI\Services;

use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;

class DeliveryAddressGrounder
{
    public const SOURCE_CUSTOMER_TEXT = 'current_customer_text';
    public const SOURCE_WORKFLOW_PRESERVED = 'workflow_preserved';
    public const SOURCE_SAVED_CONFIRMED = 'saved_address_confirmed';
    public const SOURCE_TRUSTED_PROGRAMMATIC = 'trusted_programmatic';

    private const SAVED_ADDRESS_CHOICE_PHRASES = [
        'same address',
        'saved address',
        'wahi address',
        'wohi address',
        'wahi wala',
        'wohi wala',
        'purana address',
        'purana wala address',
        'purana wala',
        'jo saved hai',
        'saved wala',
        'saved location',
        'use saved address',
        'previous address',
        'stored address',
        'same location',
    ];

    /**
     * Ground proposed delivery address against current customer text, workflow state, or explicit saved address selection.
     */
    public function ground(
        Conversation $conversation,
        ?Customer $customer,
        ?string $proposedAddress,
        ?string $currentCustomerText,
        bool $isTrustedContext = false,
        ?Cart $cart = null
    ): array {
        $proposedAddress = trim((string) $proposedAddress);
        $customerText = trim((string) $currentCustomerText);

        // 1. Trusted Programmatic Context (Must be explicit true flag)
        if ($isTrustedContext && $proposedAddress !== '') {
            return [
                'grounded' => true,
                'address' => $proposedAddress,
                'source' => self::SOURCE_TRUSTED_PROGRAMMATIC,
                'error' => null,
            ];
        }

        // 2. Check if customer text explicitly chose their saved DB address
        $savedDbAddress = trim((string) ($customer?->delivery_address ?? $customer?->address ?? ''));
        if ($savedDbAddress !== '' && $this->isSavedAddressExplicitlyChosen($customerText)) {
            return [
                'grounded' => true,
                'address' => $savedDbAddress,
                'source' => self::SOURCE_SAVED_CONFIRMED,
                'error' => null,
            ];
        }

        // 3. Ground against current customer text: proposed address must be supported by exact/conservatively normalized customer evidence
        if ($proposedAddress !== '' && $customerText !== '') {
            if ($this->isAddressPresentInText($proposedAddress, $customerText)) {
                return [
                    'grounded' => true,
                    'address' => $proposedAddress,
                    'source' => self::SOURCE_CUSTOMER_TEXT,
                    'error' => null,
                ];
            }
        }

        // 4. Ground against previously established workflow delivery address state in current conversation
        $workflowAddressState = $conversation->metadata['delivery_address_state'] ?? null;
        if (empty($workflowAddressState) && ! empty($conversation->metadata['pending_order_confirmation']['delivery_address'])) {
            $pending = $conversation->metadata['pending_order_confirmation'];
            if ((string) ($pending['business_id'] ?? '') === (string) $conversation->business_id &&
                (string) ($pending['conversation_id'] ?? '') === (string) $conversation->id &&
                ($cart === null || (string) ($pending['cart_id'] ?? '') === (string) $cart->id)) {
                $workflowAddressState = [
                    'business_id' => (string) $conversation->business_id,
                    'conversation_id' => (string) $conversation->id,
                    'cart_id' => $pending['cart_id'] ?? null,
                    'address' => $pending['delivery_address'],
                    'source' => $pending['delivery_address_source'] ?? self::SOURCE_WORKFLOW_PRESERVED,
                ];
            }
        }

        if (is_array($workflowAddressState) && ! empty($workflowAddressState['address']) && ! empty($workflowAddressState['source'])) {
            $workflowBusinessId = (string) ($workflowAddressState['business_id'] ?? '');
            $workflowConvId = (string) ($workflowAddressState['conversation_id'] ?? '');
            $workflowCartId = (string) ($workflowAddressState['cart_id'] ?? '');

            $isSameScope = ($workflowBusinessId === '' || $workflowBusinessId === (string) $conversation->business_id)
                && ($workflowConvId === '' || $workflowConvId === (string) $conversation->id);

            // Stale cart address check: if active cart exists and cart_id was recorded, they must match
            $isCartMatch = true;
            if ($cart && ! empty($workflowCartId) && $workflowCartId !== (string) $cart->id) {
                $isCartMatch = false;
            }

            if ($isSameScope && $isCartMatch) {
                $workflowAddress = (string) $workflowAddressState['address'];
                $workflowSource = (string) $workflowAddressState['source'];

                if ($proposedAddress === '' || $this::normalize($proposedAddress) === $this::normalize($workflowAddress)) {
                    return [
                        'grounded' => true,
                        'address' => $workflowAddress,
                        'source' => self::SOURCE_WORKFLOW_PRESERVED,
                        'error' => null,
                    ];
                }
            }
        }

        return [
            'grounded' => false,
            'address' => null,
            'source' => null,
            'error' => 'DELIVERY_ADDRESS_NOT_GROUNDED',
        ];
    }

    /**
     * Check if customer text explicitly chose a saved address.
     */
    public function isSavedAddressExplicitlyChosen(?string $customerText): bool
    {
        if (empty($customerText)) {
            return false;
        }

        $normalized = $this->normalize($customerText);
        foreach (self::SAVED_ADDRESS_CHOICE_PHRASES as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Persist canonical grounded workflow address + provenance to conversation metadata.
     * Binds strictly to current business, conversation, and cart.
     */
    public function persistWorkflowAddress(
        Conversation $conversation,
        string $address,
        string $source,
        ?string $cartId = null,
        ?string $sourceMessageId = null
    ): void {
        $conv = $conversation->fresh() ?? $conversation;
        $metadata = $conv->metadata ?? [];
        $metadata['delivery_address'] = $address;
        $metadata['delivery_address_state'] = [
            'business_id' => (string) $conv->business_id,
            'conversation_id' => (string) $conv->id,
            'cart_id' => $cartId ? (string) $cartId : null,
            'address' => $address,
            'source' => $source,
            'source_message_id' => $sourceMessageId,
            'confirmed_at' => now()->toIso8601String(),
        ];

        $conv->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;
    }

    /**
     * Conservative normalization of address string for presence check.
     * The normalized proposed address MUST be present in the normalized customer text,
     * or the customer text itself must equal the proposed address.
     * Token intersection and reverse partial matching are strictly prohibited.
     */
    private function isAddressPresentInText(string $proposed, string $text): bool
    {
        $normProposed = $this->normalize($proposed);
        $normText = $this->normalize($text);

        if (empty($normProposed) || empty($normText)) {
            return false;
        }

        return str_contains($normText, $normProposed) || $normText === $normProposed;
    }

    private static function normalize(string $string): string
    {
        $string = mb_strtolower(trim($string));
        $string = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $string);

        return trim(preg_replace('/\s+/', ' ', $string));
    }
}
