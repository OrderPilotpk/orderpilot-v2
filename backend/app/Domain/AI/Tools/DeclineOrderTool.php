<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Models\Conversation;

class DeclineOrderTool implements AiToolInterface
{
    public function __construct(private readonly OrderConfirmationGuard $guard) {}

    public function getName(): string
    {
        return 'Decline_Order';
    }

    public function getDescription(): string
    {
        return 'Discard the pending final order confirmation when the customer clearly rejects that summary or asks not to place the order. The cart remains available for edits.';
    }

    public function getParameters(): array
    {
        return ['type' => 'OBJECT', 'properties' => (object) []];
    }

    public function execute(array $args, array $context): array
    {
        if (! empty($context['diagnostic_read_only'])) {
            return ['error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE'];
        }

        $conversation = Conversation::query()
            ->where('business_id', $context['business_id'] ?? null)
            ->find($context['conversation_id'] ?? null);

        if (! $conversation || ! $this->guard->decline($conversation, $context['incoming_message_id'] ?? null)) {
            return ['error' => 'NO_CURRENT_ORDER_CONFIRMATION'];
        }

        return ['success' => true, 'checkout_declined' => true, 'cart_preserved' => true];
    }
}
