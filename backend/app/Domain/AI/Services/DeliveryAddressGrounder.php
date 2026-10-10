<?php

namespace App\Domain\AI\Services;

use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;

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
        mixed $authContext = null,
        ?Cart $cart = null
    ): array {
        $proposedAddress = trim((string) $proposedAddress);
        $customerText = trim((string) $currentCustomerText);

        // 1. Ground against current customer text: proposed address must be supported by exact/conservatively normalized customer evidence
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

        // 3. Trusted Programmatic Context: requires verified server-issued authorization context
        $isTrusted = ($authContext instanceof ServerIssuedAuthorizationContext)
            && $authContext->verify((string) $conversation->business_id, (string) $conversation->id, ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE);

        if ($isTrusted && $proposedAddress !== '') {
            return [
                'grounded' => true,
                'address' => $proposedAddress,
                'source' => self::SOURCE_TRUSTED_PROGRAMMATIC,
                'error' => null,
            ];
        }

        // 4. Ground against previously established workflow delivery address state in current conversation
        // Require active cart and exact non-empty business_id, conversation_id, and cart_id
        if ($cart === null) {
            return [
                'grounded' => false,
                'address' => null,
                'source' => null,
                'error' => 'DELIVERY_ADDRESS_NOT_GROUNDED',
            ];
        }

        $workflowAddressState = $conversation->metadata['delivery_address_state'] ?? null;
        if (empty($workflowAddressState) && ! empty($conversation->metadata['pending_order_confirmation']['delivery_address'])) {
            $pending = $conversation->metadata['pending_order_confirmation'];
            if (! empty($pending['business_id']) &&
                ! empty($pending['conversation_id']) &&
                ! empty($pending['cart_id']) &&
                (string) $pending['business_id'] === (string) $conversation->business_id &&
                (string) $pending['conversation_id'] === (string) $conversation->id &&
                (string) $pending['cart_id'] === (string) $cart->id) {
                $workflowAddressState = [
                    'business_id' => (string) $conversation->business_id,
                    'conversation_id' => (string) $conversation->id,
                    'cart_id' => (string) $cart->id,
                    'address' => $pending['delivery_address'],
                    'source' => $pending['delivery_address_source'] ?? self::SOURCE_WORKFLOW_PRESERVED,
                    'original_source' => $pending['delivery_address_source'] ?? null,
                ];
            }
        }

        if (is_array($workflowAddressState) && ! empty($workflowAddressState['address']) && ! empty($workflowAddressState['source'])) {
            $workflowBusinessId = (string) ($workflowAddressState['business_id'] ?? '');
            $workflowConvId = (string) ($workflowAddressState['conversation_id'] ?? '');
            $workflowCartId = (string) ($workflowAddressState['cart_id'] ?? '');

            // Legacy workflow states without exact scope fields must not be silently trusted
            if ($workflowBusinessId === '' || $workflowConvId === '' || $workflowCartId === '') {
                return [
                    'grounded' => false,
                    'address' => null,
                    'source' => null,
                    'error' => 'DELIVERY_ADDRESS_NOT_GROUNDED',
                ];
            }

            $isExactScope = ($workflowBusinessId === (string) $conversation->business_id)
                && ($workflowConvId === (string) $conversation->id)
                && ($workflowCartId === (string) $cart->id);

            if ($isExactScope) {
                $workflowAddress = (string) $workflowAddressState['address'];

                if ($proposedAddress === '' || self::normalize($proposedAddress) === self::normalize($workflowAddress)) {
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

        $normalized = self::normalize($customerText);
        foreach (self::SAVED_ADDRESS_CHOICE_PHRASES as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Authoritatively verify stored evidence for delivery provenance.
     * Rejects caller-supplied strings lacking matching stored evidence.
     */
    public function verifyProvenanceEvidence(
        Conversation $conversation,
        ?Cart $cart,
        ?Customer $customer,
        string $address,
        string $source,
        ?string $sourceMessageId = null,
        mixed $authContext = null,
        ?string $incomingText = null
    ): bool {
        $cleanAddress = trim($address);
        if ($cleanAddress === '') {
            return false;
        }

        switch ($source) {
            case self::SOURCE_CUSTOMER_TEXT:
                $candidateMsg = null;

                if (! empty($sourceMessageId)) {
                    $msg = Message::find($sourceMessageId);
                    if ($this->isValidInboundCustomerMessage($msg, $conversation, $cart)
                        && $this->isAddressPresentInText($cleanAddress, (string) $msg->content)) {
                        $candidateMsg = $msg;
                    }
                }

                if (! $candidateMsg) {
                    $state = $conversation->metadata['delivery_address_state'] ?? null;
                    if (is_array($state)) {
                        $stateCartId = (string) ($state['cart_id'] ?? '');
                        $storedMsgId = $state['source_message_id'] ?? null;

                        if (! empty($storedMsgId) && $storedMsgId !== $sourceMessageId) {
                            if ($cart === null || $stateCartId === (string) $cart->id) {
                                $msg = Message::find($storedMsgId);
                                if ($this->isValidInboundCustomerMessage($msg, $conversation, $cart)
                                    && $this->isAddressPresentInText($cleanAddress, (string) $msg->content)) {
                                    $candidateMsg = $msg;
                                }
                            }
                        }
                    }
                }

                if (! $candidateMsg) {
                    $minCreatedAt = $cart?->created_at ? $cart->created_at->copy()->subMinutes(15) : now()->subHours(1);

                    $candidateMsg = Message::where('business_id', $conversation->business_id)
                        ->where('conversation_id', $conversation->id)
                        ->where('direction', 'inbound')
                        ->whereIn('sender_type', ['customer', 'client'])
                        ->where('created_at', '>=', $minCreatedAt)
                        ->latest('created_at')
                        ->get()
                        ->first(fn ($m) => $this->isAddressPresentInText($cleanAddress, (string) $m->content));
                }

                if (! $this->isValidInboundCustomerMessage($candidateMsg, $conversation, $cart)) {
                    return false;
                }

                return $this->isAddressPresentInText($cleanAddress, (string) $candidateMsg->content);

            case self::SOURCE_SAVED_CONFIRMED:
                $savedAddress = trim((string) ($customer?->delivery_address ?? $customer?->address ?? ''));
                if ($savedAddress === '' || self::normalize($cleanAddress) !== self::normalize($savedAddress)) {
                    return false;
                }
                $candidateMsg = null;

                if (! empty($sourceMessageId)) {
                    $msg = Message::find($sourceMessageId);
                    if ($this->isValidInboundCustomerMessage($msg, $conversation, $cart)
                        && $this->isSavedAddressExplicitlyChosen((string) $msg->content)) {
                        $candidateMsg = $msg;
                    }
                }

                if (! $candidateMsg) {
                    $state = $conversation->metadata['delivery_address_state'] ?? null;
                    if (is_array($state)) {
                        $stateCartId = (string) ($state['cart_id'] ?? '');
                        $storedMsgId = $state['source_message_id'] ?? null;

                        if (! empty($storedMsgId) && $storedMsgId !== $sourceMessageId) {
                            if ($cart === null || $stateCartId === (string) $cart->id) {
                                $msg = Message::find($storedMsgId);
                                if ($this->isValidInboundCustomerMessage($msg, $conversation, $cart)
                                    && $this->isSavedAddressExplicitlyChosen((string) $msg->content)) {
                                    $candidateMsg = $msg;
                                }
                            }
                        }
                    }
                }

                if (! $candidateMsg) {
                    $minCreatedAt = $cart?->created_at ? $cart->created_at->copy()->subMinutes(15) : now()->subHours(1);

                    $candidateMsg = Message::where('business_id', $conversation->business_id)
                        ->where('conversation_id', $conversation->id)
                        ->where('direction', 'inbound')
                        ->whereIn('sender_type', ['customer', 'client'])
                        ->where('created_at', '>=', $minCreatedAt)
                        ->latest('created_at')
                        ->get()
                        ->first(fn ($m) => $this->isSavedAddressExplicitlyChosen((string) $m->content));
                }

                if (! $this->isValidInboundCustomerMessage($candidateMsg, $conversation, $cart)) {
                    return false;
                }

                return $this->isSavedAddressExplicitlyChosen((string) $candidateMsg->content);

            case self::SOURCE_WORKFLOW_PRESERVED:
                if ($cart === null) {
                    return false;
                }
                $state = $conversation->metadata['delivery_address_state'] ?? null;
                if (! is_array($state)) {
                    return false;
                }
                if ((string) ($state['business_id'] ?? '') !== (string) $conversation->business_id ||
                    (string) ($state['conversation_id'] ?? '') !== (string) $conversation->id ||
                    (string) ($state['cart_id'] ?? '') !== (string) $cart->id) {
                    return false;
                }
                if (self::normalize((string) ($state['address'] ?? '')) !== self::normalize($cleanAddress)) {
                    return false;
                }
                $origSource = (string) ($state['original_source'] ?? $state['source'] ?? '');
                if (empty($origSource) || $origSource === self::SOURCE_WORKFLOW_PRESERVED) {
                    return false;
                }

                // Recursively verify original provenance evidence chain
                return $this->verifyProvenanceEvidence(
                    $conversation,
                    $cart,
                    $customer,
                    $cleanAddress,
                    $origSource,
                    $state['source_message_id'] ?? null,
                    $authContext,
                    $incomingText
                );

            case self::SOURCE_TRUSTED_PROGRAMMATIC:
                if (! $authContext instanceof ServerIssuedAuthorizationContext) {
                    return false;
                }

                return $authContext->verify(
                    (string) $conversation->business_id,
                    (string) $conversation->id,
                    ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
                );

            default:
                return false;
        }
    }

    /**
     * Validate that a Message is a genuine persisted inbound message from the customer/client
     * for the specific conversation and business, and belongs to the active cart workflow window.
     */
    private function isValidInboundCustomerMessage(?Message $msg, Conversation $conversation, ?Cart $cart = null): bool
    {
        if (! $msg) {
            return false;
        }

        if ((string) $msg->business_id !== (string) $conversation->business_id ||
            (string) $msg->conversation_id !== (string) $conversation->id) {
            return false;
        }

        if ($msg->direction !== 'inbound') {
            return false;
        }

        if (! in_array($msg->sender_type, ['customer', 'client'], true)) {
            return false;
        }

        if ($cart !== null && $cart->created_at !== null) {
            $workflowMinTime = $cart->created_at->copy()->subMinutes(15);
            if ($msg->created_at < $workflowMinTime) {
                return false;
            }
        }

        return true;
    }

    /**
     * Persist canonical grounded workflow address + provenance to conversation metadata.
     * Binds strictly to current business, conversation, and cart, preserving original provenance chain.
     */
    public function persistWorkflowAddress(
        Conversation $conversation,
        string $address,
        string $source,
        string $cartId,
        ?string $sourceMessageId = null,
        ?string $originalSource = null,
        ?string $sourceText = null
    ): void {
        $conv = $conversation->fresh() ?? $conversation;
        $metadata = $conv->metadata ?? [];
        $existingState = $metadata['delivery_address_state'] ?? [];

        $origSource = $originalSource;
        $finalSourceMessageId = $sourceMessageId;

        $existingAddress = (string) ($existingState['address'] ?? '');
        $existingMsgId = $existingState['source_message_id'] ?? null;
        $existingOrigSource = $existingState['original_source'] ?? $existingState['source'] ?? null;
        $existingSourceText = $existingState['source_text'] ?? null;

        $finalSourceText = $sourceText;

        if (! empty($existingAddress) && self::normalize($existingAddress) === self::normalize($address)) {
            if (empty($origSource)) {
                $origSource = $existingOrigSource;
            }
            if ($source === self::SOURCE_WORKFLOW_PRESERVED || $source === self::SOURCE_TRUSTED_PROGRAMMATIC) {
                if (! empty($existingMsgId)) {
                    $finalSourceMessageId = (string) $existingMsgId;
                }
                if (! empty($existingSourceText) && $this->isAddressPresentInText($address, (string) $existingSourceText)) {
                    $finalSourceText = (string) $existingSourceText;
                }
            }
        }

        if ($source === self::SOURCE_WORKFLOW_PRESERVED) {
            if (empty($origSource)) {
                $origSource = $existingOrigSource;
            }
            if (! empty($existingMsgId)) {
                $finalSourceMessageId = (string) $existingMsgId;
            }
        } else {
            $origSource = $origSource ?: $source;
        }

        if (empty($finalSourceMessageId) && in_array($source, [self::SOURCE_CUSTOMER_TEXT, self::SOURCE_SAVED_CONFIRMED], true)) {
            $cart = Cart::find($cartId);
            $minCreatedAt = $cart?->created_at ? $cart->created_at->copy()->subMinutes(15) : now()->subHours(1);

            $matchingMsg = Message::where('business_id', $conv->business_id)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'inbound')
                ->whereIn('sender_type', ['customer', 'client'])
                ->where('created_at', '>=', $minCreatedAt)
                ->latest('created_at')
                ->get()
                ->first(function ($m) use ($address, $source) {
                    if ($source === self::SOURCE_CUSTOMER_TEXT) {
                        return $this->isAddressPresentInText($address, (string) $m->content);
                    }
                    return $this->isSavedAddressExplicitlyChosen((string) $m->content);
                });

            if ($matchingMsg) {
                $finalSourceMessageId = (string) $matchingMsg->id;
                if (empty($finalSourceText)) {
                    $finalSourceText = (string) $matchingMsg->content;
                }
            }
        }

        $metadata['delivery_address'] = $address;
        $metadata['delivery_address_state'] = [
            'business_id' => (string) $conv->business_id,
            'conversation_id' => (string) $conv->id,
            'cart_id' => (string) $cartId,
            'address' => $address,
            'source' => $source,
            'original_source' => $origSource,
            'source_message_id' => $finalSourceMessageId,
            'source_text' => $finalSourceText,
            'confirmed_at' => now()->toIso8601String(),
        ];

        $conv->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;
    }

    /**
     * Conservative normalization of address string for presence check.
     */
    public function isAddressPresentInText(string $proposed, string $text): bool
    {
        $normProposed = self::normalize($proposed);
        $normText = self::normalize($text);

        if (empty($normProposed) || empty($normText)) {
            return false;
        }

        return str_contains($normText, $normProposed) || $normText === $normProposed;
    }

    public static function normalize(string $string): string
    {
        $string = mb_strtolower(trim($string));
        $string = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $string);

        return trim(preg_replace('/\s+/', ' ', $string));
    }
}
