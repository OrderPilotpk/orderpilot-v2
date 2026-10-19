<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Models\Conversation;
use App\Models\Message;

class SetCustomerNameTool implements AiToolInterface
{
    public function __construct(private readonly CustomerChoiceGrounder $grounder) {}

    public function getName(): string
    {
        return 'Set_Customer_Name';
    }

    public function getDescription(): string
    {
        return 'Save the customer\'s name only when they clearly identify themselves or explicitly correct their name. Never infer a name from a casual statement. Quote their name exactly from the current message.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'name' => [
                    'type' => 'STRING',
                    'description' => 'Customer name exactly as supplied by the customer.',
                ],
            ],
            'required' => ['name'],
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
        $name = trim((string) ($args['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80 || ! preg_match('/\A[\p{L}\p{M}][\p{L}\p{M}\s\'\-\.]*\z/u', $name)) {
            return ['success' => false, 'error' => 'INVALID_CUSTOMER_NAME'];
        }
        if (! $this->grounder->hasCustomerTextEvidence($customerText, $name)) {
            return ['success' => false, 'error' => 'CUSTOMER_NAME_EVIDENCE_REQUIRED'];
        }

        $conversation = Conversation::query()->where('business_id', $businessId)->with('customer')->find($conversationId);
        $message = Message::query()
            ->where('business_id', $businessId)
            ->where('conversation_id', $conversationId)
            ->where('direction', 'inbound')
            ->whereIn('sender_type', ['customer', 'client'])
            ->find($messageId);
        if (! $conversation?->customer || ! $message || (string) $message->content !== (string) $customerText) {
            return ['success' => false, 'error' => 'CURRENT_CUSTOMER_MESSAGE_REQUIRED'];
        }

        $conversation->customer->update(['name' => $name]);

        return ['success' => true, 'customer_name' => $name];
    }
}
