<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Models\Conversation;
use App\Models\Message;

class ResolveItemProposalTool implements AiToolInterface
{
    public function __construct(
        private readonly CustomerChoiceGrounder $grounder,
        private readonly AddToCartTool $addToCart
    ) {}

    public function getName(): string
    {
        return 'Resolve_Item_Proposal';
    }

    public function getDescription(): string
    {
        return 'Record the customer decision about the active, previously proposed cart item. Choose accept only when the customer agrees to that proposal; choose decline when they reject it. Do not use for a new or changed item request.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'decision' => [
                    'type' => 'STRING',
                    'enum' => ['accept', 'decline'],
                    'description' => 'Your interpretation of the customer response to the active proposal.',
                ],
            ],
            'required' => ['decision'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        if (! empty($context['diagnostic_read_only'])) {
            return ['success' => false, 'error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE'];
        }

        $decision = (string) ($args['decision'] ?? '');
        if (! in_array($decision, ['accept', 'decline'], true)) {
            return ['success' => false, 'error' => 'INVALID_PROPOSAL_DECISION'];
        }

        $conversation = Conversation::where('business_id', $context['business_id'] ?? null)
            ->find($context['conversation_id'] ?? null);
        $message = Message::where('business_id', $context['business_id'] ?? null)
            ->where('conversation_id', $context['conversation_id'] ?? null)
            ->where('direction', 'inbound')
            ->find($context['incoming_message_id'] ?? null);
        if (! $conversation || ! $message || $conversation->handling_mode === 'human') {
            return ['success' => false, 'error' => 'PROPOSAL_CONTEXT_UNAVAILABLE'];
        }

        $pending = $this->grounder->peekPendingClarification($conversation);
        if (($pending['type'] ?? null) !== 'item_proposal' || ($pending['_validity'] ?? null) !== 'active') {
            return ['success' => false, 'error' => 'NO_ACTIVE_ITEM_PROPOSAL'];
        }
        if (! empty($pending['source_message_id']) && (string) $pending['source_message_id'] === (string) $message->id) {
            return ['success' => false, 'error' => 'CUSTOMER_RESPONSE_REQUIRED'];
        }

        if ($decision === 'decline') {
            $this->grounder->clearPendingClarification($conversation);

            return ['success' => true, 'decision' => 'decline', 'cart_unchanged' => true];
        }

        $result = $this->addToCart->execute([
            'item_id' => (string) $pending['menu_item_id'],
            'variant_id' => $pending['variant_id'] ?? null,
            'quantity' => max(1, (int) ($pending['quantity'] ?? 1)),
        ], array_merge($context, [
            'trusted_programmatic_context' => true,
            'incoming_text' => $message->content,
            'proposal_accept_authorization' => ServerIssuedAuthorizationContext::issue(
                $conversation->business_id,
                $conversation->id,
                ServerIssuedAuthorizationContext::OP_ITEM_PROPOSAL_ACCEPT
            ),
        ]));

        if (empty($result['success'])) {
            return array_merge(['success' => false, 'decision' => 'accept'], $result);
        }

        $freshConversation = $conversation->fresh();
        $this->grounder->clearPendingClarification($freshConversation);
        $metadata = $freshConversation->fresh()->metadata ?? [];
        if (isset($metadata['pending_order_confirmation'])) {
            $metadata['pending_order_confirmation']['state'] = 'stale';
            $freshConversation->update(['metadata' => $metadata]);
        }

        return array_merge($result, ['success' => true, 'decision' => 'accept']);
    }
}
