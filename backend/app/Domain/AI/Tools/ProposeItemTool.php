<?php

namespace App\Domain\AI\Tools;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Models\Business;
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

        // 5. Verify customer explicit order intent & requested quantity from recent customer context
        $incomingText = $context['incoming_text'] ?? null;
        $customerMessages = Message::where('conversation_id', $conversationId)
            ->where('direction', 'inbound')
            // A proposal must be grounded in the same 60-minute context window as the AI runtime.
            ->where('created_at', '>=', now()->subMinutes(60))
            ->latest('created_at')
            ->take(8)
            ->pluck('content')
            ->all();

        if ($incomingText !== null && ! in_array($incomingText, $customerMessages, true)) {
            array_unshift($customerMessages, $incomingText);
        }

        // Verify that at least one recent customer message matches the item and expresses order intent
        $matchingMessage = null;
        $extractedQuantity = null;

        foreach ($customerMessages as $text) {
            $clean = mb_strtolower(trim($text));

            // 1. Check for cancellation / rejection in this message
            if ($this->isCancellationOrRejection($clean)) {
                if ($this->cancellationAppliesToItem($clean, $targetItem)) {
                    // Latest relevant customer intent for this item is a cancellation!
                    // Clear any matching obsolete item_proposal without wiping unrelated pending state (e.g. variant_selection)
                    $this->clearPendingProposalIfMatches($conversation, $targetItem, true);

                    return [
                        'success' => false,
                        'error' => 'CUSTOMER_INTENT_UNGROUNDED',
                        'message' => "Customer recently cancelled or rejected '{$targetItem->name}'. Proposals cannot be made for cancelled items.",
                    ];
                }
                // Cancellation was for a different item; continue checking older messages for $targetItem
                continue;
            }

            // 2. Guard: Informational queries cannot authorize a proposal
            if ($this->grounder->isInformationalQuery($clean)) {
                continue;
            }

            // 3. Check for positive order intent (do not infer authorization merely from item keyword)
            $hasPositiveIntent = $this->grounder->containsExplicitItemOrderIntent($clean)
                || preg_match('/\b(?:kahan\s*ga[ye]|bhi\s*the|shamil\s*the)\b/iu', $clean);

            if (! $hasPositiveIntent || $this->grounder->isSegmentNegated($clean)) {
                continue;
            }

            // 4. Check if this positive message references $targetItem
            if ($this->isMessageRelevantToItem($clean, $targetItem)) {
                $nameTokens = array_values(array_filter(preg_split('/[\s\-_,\.\/]+/u', mb_strtolower(trim($targetItem->name))), fn ($t) => mb_strlen($t) >= 3));
                $matchingMessage = $text;
                $variantNames = array_filter([$variant?->name, 'large', 'medium', 'small', 'regular', 'family', 'jumbo']);
                $variantCombos = [];
                foreach ($variantNames as $vn) {
                    $variantCombos[] = "{$vn} {$targetItem->name}";
                    foreach ($nameTokens as $tok) {
                        $variantCombos[] = "{$vn} {$tok}";
                    }
                }
                $anchors = array_filter(array_merge($variantCombos, [$targetItem->name], $targetItem->aliases ?? [], $nameTokens));
                $extractedQuantity = $this->grounder->extractGenericRequestQuantityFromText($text, $anchors, null);
                break; // Found newest valid positive request; stop
            }
        }

        if ($matchingMessage === null) {
            $this->clearPendingProposalIfMatches($conversation, $targetItem, false);

            return [
                'success' => false,
                'error' => 'CUSTOMER_INTENT_UNGROUNDED',
                'message' => "Customer has not recently requested '{$targetItem->name}'. Proposals must be anchored in recent customer requests.",
            ];
        }

        $proposedQuantity = max(1, (int) ($args['quantity'] ?? 1));
        $verifiedQuantity = $extractedQuantity !== null ? max(1, $extractedQuantity) : $proposedQuantity;

        // 6. Persist structured pending item proposal in conversation metadata
        $this->grounder->storePendingItemProposal($conversation, $targetItem, $verifiedQuantity, $variant?->id);
        $persistedProposal = $conversation->fresh()->metadata['pending_clarification'] ?? null;

        $variantName = $variant?->name;
        $itemDesc = $variantName ? "{$targetItem->name} ({$variantName})" : $targetItem->name;
        $qtyText = $verifiedQuantity > 1 ? "{$verifiedQuantity}x " : '';
        $question = "Kya main {$qtyText}{$itemDesc} aap ke order mein shamil kar doon?";

        return [
            'success' => true,
            'status' => 'item_proposal_stored',
            'item_id' => (string) $targetItem->id,
            'item_name' => (string) $targetItem->name,
            'variant_id' => $variant ? (string) $variant->id : null,
            'variant_name' => $variantName,
            'quantity' => $verifiedQuantity,
            'proposal_question' => $question,
            'guidance' => "Proposal stored for {$qtyText}{$itemDesc}. Ask customer: '{$question}'",
            'action_receipt' => [
                'result' => 'proposal_stored',
                'persisted' => is_array($persistedProposal)
                    && ($persistedProposal['type'] ?? null) === 'item_proposal'
                    && (string) ($persistedProposal['menu_item_id'] ?? '') === (string) $targetItem->id,
            ],
        ];
    }

    /**
     * Clear pending clarification ONLY if it is an item_proposal matching the target item or being cancelled.
     * Preserves unrelated pending clarifications (e.g. variant_selection, item_selection).
     */
    protected function clearPendingProposalIfMatches(Conversation $conversation, MenuItem $targetItem, bool $isCancellation = false): void
    {
        $pending = $this->grounder->peekPendingClarification($conversation);
        if (! is_array($pending) || ($pending['type'] ?? '') !== 'item_proposal') {
            return;
        }

        if ($isCancellation || (string) ($pending['menu_item_id'] ?? '') === (string) $targetItem->id) {
            $this->grounder->clearPendingClarification($conversation);
        }
    }

    /**
     * Check if text expresses cancellation or rejection intent.
     */
    protected function isCancellationOrRejection(string $cleanText): bool
    {
        if ($this->grounder->hasCustomerRemovalIntent($cleanText)) {
            return true;
        }

        return (bool) preg_match('/\b(?:cancel|hata\s*(?:do|dein|dijiye|o)?|nikal\s*(?:do|dein|dijiye|o)?|khatam|mat\s*(?:bhejo|kardo|krdo|kar\s*do|banao)|nahi\s*(?:chahiye|chahye|lena|karna|krna|mangwaya|rakhna)|nhi\s*(?:chahiye|chahye|lena|karna|krna|mangwaya|rakhna)|drop|remove|delete)\b/iu', $cleanText);
    }

    /**
     * Determine if a cancellation message applies to the target item specifically, or is an unconditioned general cancellation.
     */
    protected function cancellationAppliesToItem(string $cleanText, MenuItem $item): bool
    {
        // 1. If it mentions the target item (by name, alias, or token), it definitely applies
        if ($this->isMessageRelevantToItem($cleanText, $item)) {
            return true;
        }

        // 2. If it mentions a different specific category or food item, it does NOT apply to this item
        $itemNameLower = mb_strtolower(trim($item->name));
        $isPizza = str_contains($itemNameLower, 'pizza');
        $isBurger = str_contains($itemNameLower, 'burger');

        if ($isBurger && str_contains($cleanText, 'pizza')) {
            return false;
        }
        if ($isPizza && preg_match('/\b(?:burger|burgers|sandwich|wrap|roll)\b/iu', $cleanText)) {
            return false;
        }
        if (preg_match('/\b(?:biryani|deal|fries|drink|pepsi|coke|sauce|rice)\b/iu', $cleanText)) {
            return false;
        }

        // 3. Otherwise, it is an unconditioned general cancellation (e.g. "cancel kar do", "nahi bhai cancel kardo")
        return true;
    }

    /**
     * Check if a message references the target menu item.
     */
    protected function isMessageRelevantToItem(string $cleanText, MenuItem $item): bool
    {
        $itemNameLower = mb_strtolower(trim($item->name));
        if (str_contains($cleanText, $itemNameLower)) {
            return true;
        }

        if (! empty($item->aliases) && is_array($item->aliases)) {
            foreach ($item->aliases as $alias) {
                $aliasLower = mb_strtolower(trim($alias));
                if ($aliasLower !== '' && str_contains($cleanText, $aliasLower)) {
                    return true;
                }
            }
        }

        // Exclude cross-category false positive matches
        $isPizza = str_contains($itemNameLower, 'pizza');
        $isBurger = str_contains($itemNameLower, 'burger');
        if ($isPizza && preg_match('/\b(?:burger|burgers|sandwich|wrap|roll)\b/iu', $cleanText) && ! str_contains($cleanText, 'pizza')) {
            return false;
        }
        if ($isBurger && str_contains($cleanText, 'pizza') && ! preg_match('/\b(?:burger|burgers)\b/iu', $cleanText)) {
            return false;
        }

        $nameTokens = array_values(array_filter(
            preg_split('/[\s\-_,\.\/]+/u', $itemNameLower),
            fn ($t) => mb_strlen($t) >= 3
        ));

        foreach ($nameTokens as $tok) {
            if (preg_match('/(?:\b|_|^|[^a-zA-Z0-9])'.preg_quote($tok, '/').'(?:\b|_|$|[^a-zA-Z0-9])/iu', $cleanText)) {
                return true;
            }
        }

        return false;
    }
}
