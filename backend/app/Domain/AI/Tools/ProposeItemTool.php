<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\Message;

class ProposeItemTool implements AiToolInterface
{
    public function __construct(
        private readonly CustomerChoiceGrounder $grounder = new CustomerChoiceGrounder,
        private readonly OrderConfirmationGuard $confirmationGuard = new OrderConfirmationGuard
    ) {}

    public function getName(): string
    {
        return 'Propose_Item';
    }

    public function getDescription(): string
    {
        return 'Propose an available menu item, variant, or recommendation to the customer when they inquire about an item or ask for recommendations. Do NOT use this when the customer explicitly asks to add, order, or include an item (use Add_To_Cart directly).';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'item_id' => [
                    'type' => 'STRING',
                    'description' => 'The canonical menu item ID obtained from Search_Catalog, or canonical item name.',
                ],
                'variant_id' => [
                    'type' => 'STRING',
                    'description' => 'Optional variant ID (UUID) or variant name for items with multiple sizes/variants.',
                ],
                'quantity' => [
                    'type' => 'INTEGER',
                    'description' => 'Proposed quantity (must match what customer requested). Defaults to 1.',
                ],
            ],
            'required' => ['item_id'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        $conversationId = $context['conversation_id'] ?? null;

        if (! $businessId || ! $conversationId) {
            return [
                'success' => false,
                'error' => 'MISSING_CONTEXT',
                'message' => 'Missing business_id or conversation_id in tool context',
            ];
        }

        if (! empty($context['diagnostic_read_only'])) {
            return [
                'success' => false,
                'error' => 'MUTATION_DISABLED_IN_DIAGNOSTIC_MODE',
                'message' => 'Mutations are strictly prohibited in diagnostic read-only mode.',
            ];
        }

        $conversation = Conversation::find($conversationId);
        if (! $conversation) {
            return [
                'success' => false,
                'error' => 'CONVERSATION_NOT_FOUND',
                'message' => 'Conversation not found.',
            ];
        }

        // 1. Guard: Automation disabled in human takeover mode
        if (($conversation->handling_mode ?? '') === 'human') {
            return [
                'success' => false,
                'error' => 'HUMAN_TAKEOVER_ACTIVE',
                'message' => 'Automation is disabled in human takeover mode.',
            ];
        }

        // 2. Guard: Cannot propose items while awaiting final checkout confirmation
        $pendingConfirmation = $this->confirmationGuard->getPending($conversation);
        if ($pendingConfirmation && ($pendingConfirmation['state'] ?? '') === OrderConfirmationGuard::STATE_AWAITING) {
            return [
                'success' => false,
                'error' => 'ACTIVE_CHECKOUT_CONFLICT',
                'message' => 'Cannot propose new items while order confirmation is awaiting.',
            ];
        }

        // 3. Ground target item against same business/tenant catalog
        $rawItemId = trim((string) ($args['item_id'] ?? ''));
        $targetItem = MenuItem::where('business_id', $businessId)->find($rawItemId)
            ?? MenuItem::where('business_id', $businessId)->where('name', $rawItemId)->first();

        if (! $targetItem || ! $targetItem->is_available) {
            return [
                'success' => false,
                'error' => 'ITEM_UNAVAILABLE',
                'message' => "Menu item '{$rawItemId}' is unavailable or does not exist.",
            ];
        }

        // 4. Ground variant if item has multiple variants
        $availableVariants = ($targetItem->variants ?? collect())->filter(fn ($v) => $v->is_available !== false)->values();
        $rawVariantId = trim((string) ($args['variant_id'] ?? ''));
        $variant = null;

        if ($availableVariants->isNotEmpty()) {
            if ($rawVariantId !== '') {
                $variant = $availableVariants->firstWhere('id', $rawVariantId)
                    ?? $availableVariants->first(fn ($v) => mb_strtolower($v->name) === mb_strtolower($rawVariantId));
            }

            if (! $variant && $availableVariants->count() > 1) {
                return [
                    'success' => false,
                    'error' => 'VARIANT_REQUIRED',
                    'message' => "'{$targetItem->name}' has multiple variants. Please specify a valid variant.",
                ];
            }
        }

        // The model decides whether a proposal is appropriate. Laravel only binds
        // the proposed catalog item to the current customer turn and constrains
        // quantity; this is not an authorization to mutate the cart.
        $incomingMessageId = (string) ($context['incoming_message_id'] ?? '');
        $sourceMessage = $incomingMessageId !== ''
            ? Message::where('business_id', $businessId)
                ->where('conversation_id', $conversationId)
                ->where('direction', 'inbound')
                ->find($incomingMessageId)
            : null;
        if (! $sourceMessage && $incomingMessageId === '' && trim((string) ($context['incoming_text'] ?? '')) !== '') {
            $sourceMessage = Message::where('business_id', $businessId)
                ->where('conversation_id', $conversationId)
                ->where('direction', 'inbound')
                ->where('content', (string) $context['incoming_text'])
                ->latest('created_at')
                ->first();
        }
        if (! $sourceMessage || $sourceMessage->created_at->lt(now()->subMinutes(60))) {
            return [
                'success' => false,
                'error' => 'CUSTOMER_TURN_REQUIRED',
                'message' => 'A current customer turn is required for a proposal.',
            ];
        }

        $pendingChoice = $this->grounder->peekPendingClarification($conversation);
        if (in_array($pendingChoice['type'] ?? null, ['variant_selection', 'item_selection'], true)
            && ($pendingChoice['_validity'] ?? null) === 'active') {
            return [
                'success' => false,
                'error' => 'ACTIVE_CLARIFICATION_CONFLICT',
                'message' => 'Resolve the active menu choice before proposing another item.',
            ];
        }

        $nameTokens = array_values(array_filter(
            preg_split('/[\s\-_,\.\/]+/u', mb_strtolower(trim($targetItem->name))),
            fn ($token) => mb_strlen($token) >= 3
        ));
        $variantAnchors = [];
        if ($variant) {
            $variantAnchors[] = $variant->name.' '.$targetItem->name;
            foreach ($nameTokens as $token) {
                $variantAnchors[] = $variant->name.' '.$token;
            }
        }
        $anchors = array_filter(array_merge($variantAnchors, [$targetItem->name], (array) ($targetItem->aliases ?? []), $nameTokens));
        $explicitQuantity = $this->grounder->extractGenericRequestQuantityFromText(
            (string) $sourceMessage->content,
            $anchors,
            null
        );
        $verifiedQuantity = $explicitQuantity !== null ? max(1, $explicitQuantity) : 1;

        // Persist structured pending item proposal in conversation metadata.
        $this->grounder->storePendingItemProposal($conversation, $targetItem, $verifiedQuantity, $variant?->id, (string) $sourceMessage->id);
        $persistedProposal = $conversation->fresh()->metadata['pending_clarification'] ?? null;

        $variantName = $variant?->name;

        return [
            'success' => true,
            'status' => 'item_proposal_stored',
            'item_id' => (string) $targetItem->id,
            'item_name' => (string) $targetItem->name,
            'variant_id' => $variant ? (string) $variant->id : null,
            'variant_name' => $variantName,
            'quantity' => $verifiedQuantity,
            'cart_unchanged' => true,
            'action_receipt' => [
                'result' => 'proposal_stored',
                'persisted' => is_array($persistedProposal)
                    && ($persistedProposal['type'] ?? null) === 'item_proposal'
                    && (string) ($persistedProposal['menu_item_id'] ?? '') === (string) $targetItem->id,
            ],
        ];
    }
}
