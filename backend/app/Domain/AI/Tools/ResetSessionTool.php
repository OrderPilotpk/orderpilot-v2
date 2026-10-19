<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Models\Conversation;
use App\Models\Message;

class ResetSessionTool implements AiToolInterface
{
    public function __construct(
        private readonly ConversationSessionManager $sessions,
        private readonly CustomerChoiceGrounder $grounder
    ) {}

    public function getName(): string
    {
        return 'Reset_Session';
    }

    public function getDescription(): string
    {
        return 'Start a fresh conversation/order only when the customer clearly asks to discard the active cart or start over. Quote the exact request in reset_evidence. Placed orders and saved customer details are preserved.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'reset_evidence' => [
                    'type' => 'STRING',
                    'description' => 'Exact span of the current customer message requesting a fresh start.',
                ],
            ],
            'required' => ['reset_evidence'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        if (! empty($context['diagnostic_read_only'])) {
            return ['success' => false, 'error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE'];
        }

        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;
        $messageId = $context['incoming_message_id'] ?? null;
        $customerText = $context['incoming_text'] ?? null;
        if (! $this->grounder->hasCustomerTextEvidence($customerText, isset($args['reset_evidence']) ? (string) $args['reset_evidence'] : null)) {
            return ['success' => false, 'error' => 'CUSTOMER_RESET_EVIDENCE_REQUIRED'];
        }

        $conversation = Conversation::query()->where('business_id', $businessId)->find($conversationId);
        $message = Message::query()
            ->where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('direction', 'inbound')
            ->whereIn('sender_type', ['customer', 'client'])
            ->find($messageId);
        if (! $conversation || ! $message || (string) $message->content !== (string) $customerText) {
            return ['success' => false, 'error' => 'CURRENT_CUSTOMER_MESSAGE_REQUIRED'];
        }

        $this->sessions->handleResetCommand($conversation, $message);

        return [
            'success' => true,
            'session_reset' => true,
            'active_cart_abandoned' => true,
            'placed_orders_preserved' => true,
            'customer_profile_preserved' => true,
        ];
    }
}
