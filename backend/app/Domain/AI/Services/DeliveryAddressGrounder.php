<?php

namespace App\Domain\AI\Services;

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
        bool $isTrustedContext = false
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

        // 3. Ground against current customer text (if address/location mentioned in current message)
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
        if (is_array($workflowAddressState) && ! empty($workflowAddressState['address']) && ! empty($workflowAddressState['source'])) {
            $workflowAddress = (string) $workflowAddressState['address'];
            $workflowSource = (string) $workflowAddressState['source'];

            // If proposed address matches workflow address OR proposed address is empty, reuse workflow address
            if ($proposedAddress === '' || $this::normalize($proposedAddress) === $this::normalize($workflowAddress)) {
                return [
                    'grounded' => true,
                    'address' => $workflowAddress,
                    'source' => self::SOURCE_WORKFLOW_PRESERVED,
                    'error' => null,
                ];
            }
        }

        // 5. Customer text itself might be a direct raw address payload even if model didn't propose it
        if ($proposedAddress === '' && $customerText !== '' && ! $this->isVoiceOrNonAddressText($customerText)) {
            if (mb_strlen($customerText) >= 3 && mb_strlen($customerText) <= 250) {
                return [
                    'grounded' => true,
                    'address' => $customerText,
                    'source' => self::SOURCE_CUSTOMER_TEXT,
                    'error' => null,
                ];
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
     */
    public function persistWorkflowAddress(
        Conversation $conversation,
        string $address,
        string $source,
        ?string $sourceMessageId = null
    ): void {
        $metadata = $conversation->metadata ?? [];
        $metadata['delivery_address'] = $address;
        $metadata['delivery_address_state'] = [
            'address' => $address,
            'source' => $source,
            'source_message_id' => $sourceMessageId,
            'confirmed_at' => now()->toIso8601String(),
        ];

        $conversation->update(['metadata' => $metadata]);
    }

    /**
     * Conservative normalization of address string for presence check.
     */
    private function isAddressPresentInText(string $proposed, string $text): bool
    {
        $normProposed = $this->normalize($proposed);
        $normText = $this->normalize($text);

        if (empty($normProposed) || empty($normText)) {
            return false;
        }

        // Substring check
        if (str_contains($normText, $normProposed)) {
            return true;
        }

        // Reverse check: text might be short street/area name inside proposed
        if (mb_strlen($normText) >= 4 && str_contains($normProposed, $normText)) {
            return true;
        }

        // Token intersection check (at least 60% of address tokens present in customer text)
        $proposedTokens = array_filter(explode(' ', $normProposed), fn ($t) => mb_strlen($t) > 1);
        if (empty($proposedTokens)) {
            return false;
        }

        $matchedCount = 0;
        foreach ($proposedTokens as $token) {
            if (str_contains($normText, $token)) {
                $matchedCount++;
            }
        }

        return ($matchedCount / count($proposedTokens)) >= 0.6;
    }

    private function isVoiceOrNonAddressText(string $text): bool
    {
        $normalized = $this->normalize($text);
        if (str_contains($normalized, 'voice') || str_contains($normalized, 'audio') || str_starts_with($normalized, '🎤')) {
            return true;
        }
        return false;
    }

    private static function normalize(string $string): string
    {
        $string = mb_strtolower(trim($string));
        $string = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $string);
        return trim(preg_replace('/\s+/', ' ', $string));
    }
}
