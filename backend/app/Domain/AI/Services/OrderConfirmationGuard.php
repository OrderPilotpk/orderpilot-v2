<?php

namespace App\Domain\AI\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OrderConfirmationGuard
{
    public const STATE_AWAITING = 'awaiting_final_confirmation';

    public const STATE_AUTHORIZED = 'authorized';

    public const STATE_STALE = 'stale';

    /**
     * Affirmative phrases for explicit confirmation (strictly exact or anchored matches).
     */
    private const CONFIRMATION_ALLOWLIST = [
        'ok',
        'okay',
        'yes',
        'haan',
        'han',
        'ji',
        'jee',
        'theek hai',
        'confirm',
        'confirm order',
        'place order',
        'order confirm kar dein',
        'order confirm kardein',
        'order confirm kar do',
        'order confirm kardo',
        'order confirm krdo',
        'order confirm kr do',
        'confirm kar dein',
        'confirm kardein',
        'confirm kar do',
        'confirm kardo',
        'confirm krdo',
        'confirm kr do',
        'bilkul confirm',
        'bilkul confirm kardo',
        'bilkul confirm krdo',
        'bilkul confirm kar dein',
        'bilkul confirm kardein',
        'ji bilkul confirm',
        'ji bilkul confirm kardo',
        'ji bilkul confirm krdo',
        'ji bilkul confirm kar dein',
        'ji bilkul confirm kardein',
        'kar dein',
        'kardein',
        'order place kar do',
        'order place kardo',
        'order place krdo',
        'place kardo',
        'place krdo',
        'proceed',
        'yep',
        'yeah',
        'sure',
        'done',
        'ha',
        'haa',
        'hnn',
        'kar do',
        'kardo',
        'krdo',
        'kr do',
        'kro',
        'kar kro',
        'sahi hai',
        'han krdo',
        'haan krdo',
        'han kardo',
        'haan kardo',
        'han kro',
        'haan kro',
        'g krdo',
        'g kardo',
        'g kro',
        'ji krdo',
        'jee krdo',
        'ji kardo',
        'jee kardo',
        'ji kro',
        'jee kro',
        'ji confirm krdo',
        'ji confirm kardo',
        'ji confirm',
        'han confirm',
        'haan confirm',
        'confirm kr order',
        'confirm kar order',
        'order confirm kro',
        'confirm kro',
        'bilkul',
        'ji bilkul',
        'bilkul krdo',
        'bilkul kardo',
        'bilkul kro',
        'sahi hai krdo',
        'theek hai krdo',
        'bhai krdo',
        'han ji',
        'haan ji',
        'ji haan',
        'ji han',
        'ye',
        'yup',
    ];

    /**
     * Negative phrases for explicit cancellation / rejection.
     */
    private const REJECTION_ALLOWLIST = [
        'no',
        'nahi',
        'nhi',
        'na',
        'nah',
        'cancel',
        'cancel order',
        "don't place",
        'dont place',
        'change it',
        'mat karo',
        'reh ne do',
        'rehne do',
        'nahi chahiye',
        'cancel kar do',
        'cancel kardo',
        'cancel krdo',
        'mat krdo',
        'nahi krdo',
        'nhi krdo',
        'stop',
    ];

    /**
     * Calculate canonical line-item fingerprint of a cart.
     * Incorporates item IDs, deal IDs, variants, quantities, add-ons, and special instructions.
     */
    public function calculateCartFingerprint(Cart $cart): string
    {
        $cart->loadMissing('items');
        $items = $cart->items->map(function (CartItem $item) {
            $addOns = is_array($item->add_ons_snapshot) ? $item->add_ons_snapshot : [];
            ksort($addOns);

            return [
                'menu_item_id' => (string) ($item->menu_item_id ?? ''),
                'menu_deal_id' => (string) ($item->menu_deal_id ?? ''),
                'variant_id' => (string) ($item->variant_id ?? ''),
                'quantity' => (int) $item->quantity,
                'add_ons' => $addOns,
                'special_instructions' => trim((string) ($item->special_instructions ?? '')),
                'line_total' => (float) $item->line_total,
            ];
        })->sortBy(function ($item) {
            return $item['menu_item_id'].':'.$item['menu_deal_id'].':'.$item['variant_id'].':'.$item['quantity'].':'.$item['special_instructions'].':'.json_encode($item['add_ons']);
        })->values()->all();

        return hash('sha256', json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Prepare an explicit awaiting-final-confirmation state snapshot in conversation metadata.
     */
    public function prepare(Conversation $conversation, Cart $cart, array $params, ?string $preparedFromMessageId = null): array
    {
        $subtotal = round((float) ($params['subtotal'] ?? $cart->subtotal), 2);
        $fulfillmentType = (string) ($params['fulfillment_type'] ?? 'delivery');
        $deliveryFee = $fulfillmentType === 'pickup'
            ? 0.00
            : round((float) ($params['delivery_fee'] ?? $cart->delivery_fee), 2);
        $discount = round((float) ($params['discount'] ?? $cart->discount), 2);
        $total = $fulfillmentType === 'pickup'
            ? max(0.00, round($subtotal - $discount, 2))
            : round((float) ($params['total'] ?? $cart->total), 2);

        $deliveryAddress = $fulfillmentType === 'pickup' ? 'Pickup / Counter' : ($params['delivery_address'] ?? null);
        $deliveryAddressSource = $fulfillmentType === 'pickup' ? null : ($params['delivery_address_source'] ?? null);
        $paymentMethod = (string) ($params['payment_method'] ?? 'cod');
        $notes = $params['notes'] ?? null;

        $snapshotId = 'snap_'.(string) Str::uuid();

        $snapshot = [
            'state' => self::STATE_AWAITING,
            'snapshot_id' => $snapshotId,
            'confirmation_token' => Str::random(32),
            'business_id' => (string) $conversation->business_id,
            'conversation_id' => (string) $conversation->id,
            'cart_id' => (string) $cart->id,
            'cart_version' => (int) ($cart->version ?? 1),
            'cart_fingerprint' => $this->calculateCartFingerprint($cart),
            'subtotal' => $subtotal,
            'delivery_fee' => $deliveryFee,
            'discount' => $discount,
            'total' => $total,
            'fulfillment_type' => $fulfillmentType,
            'delivery_address' => $deliveryAddress,
            'delivery_address_source' => $deliveryAddressSource,
            'payment_method' => $paymentMethod,
            'notes' => $notes,
            'prepared_from_message_id' => $preparedFromMessageId,
            'created_at' => now()->toIso8601String(),
            'prompt_issued' => false,
            'prompt_issued_at' => null,
            'prompt_message_id' => null,
            'prompt_snapshot_id' => null,
            'prompt_issuance_failed' => false,
            'authorized' => false,
            'confirmed_by_message_id' => null,
            'confirmed_at' => null,
        ];

        $conv = $conversation->fresh() ?? $conversation;
        $metadata = $conv->metadata ?? [];
        $metadata['pending_order_confirmation'] = $snapshot;
        unset($metadata['pending_clarification']);

        if ($fulfillmentType === 'delivery' && ! empty($deliveryAddress) && ! empty($deliveryAddressSource)) {
            $existingState = $metadata['delivery_address_state'] ?? [];
            $existingMsgId = is_array($existingState) ? ($existingState['source_message_id'] ?? null) : null;
            $existingOrigSource = is_array($existingState) ? ($existingState['original_source'] ?? $existingState['source'] ?? null) : null;

            $finalMsgId = null;
            $grounder = app(DeliveryAddressGrounder::class);

            $explicitMsgId = $params['delivery_address_source_message_id'] ?? null;
            if (! empty($explicitMsgId)) {
                $expMsg = Message::find($explicitMsgId);
                if ($expMsg) {
                    $expContent = (string) $expMsg->content;
                    $isTextMatch = $grounder->isAddressPresentInText($deliveryAddress, $expContent);
                    $isSavedMatch = ($deliveryAddressSource === DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED)
                        && $grounder->isSavedAddressExplicitlyChosen($expContent, $conversation);

                    if ($isTextMatch || $isSavedMatch) {
                        $finalMsgId = (string) $explicitMsgId;
                    }
                }
            }

            if (empty($finalMsgId) && ! empty($existingMsgId)) {
                $existingMsg = Message::find($existingMsgId);
                if ($existingMsg) {
                    $existingContent = (string) $existingMsg->content;
                    $isTextMatch = $grounder->isAddressPresentInText($deliveryAddress, $existingContent);
                    $isSavedMatch = ($existingOrigSource === DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED || $deliveryAddressSource === DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED)
                        && $grounder->isSavedAddressExplicitlyChosen($existingContent, $conversation);

                    if ($isTextMatch || $isSavedMatch) {
                        $finalMsgId = (string) $existingMsgId;
                    }
                }
            }

            if (empty($finalMsgId) && ! empty($preparedFromMessageId)) {
                $prepMsg = Message::find($preparedFromMessageId);
                if ($prepMsg) {
                    $prepContent = (string) $prepMsg->content;
                    $isTextMatch = $grounder->isAddressPresentInText($deliveryAddress, $prepContent);
                    $isSavedMatch = ($deliveryAddressSource === DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED)
                        && $grounder->isSavedAddressExplicitlyChosen($prepContent, $conversation);

                    if ($isTextMatch || $isSavedMatch) {
                        $finalMsgId = (string) $preparedFromMessageId;
                    }
                }
            }

            $metadata['delivery_address'] = $deliveryAddress;
            $metadata['delivery_address_state'] = [
                'business_id' => (string) $conversation->business_id,
                'conversation_id' => (string) $conversation->id,
                'cart_id' => (string) $cart->id,
                'address' => $deliveryAddress,
                'source' => $deliveryAddressSource,
                'original_source' => $existingOrigSource ?: $deliveryAddressSource,
                'source_message_id' => $finalMsgId,
                'confirmed_at' => now()->toIso8601String(),
            ];
        }

        $conv->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;

        return $snapshot;
    }

    /**
     * Mark confirmation summary prompt as successfully queued/sent to the customer.
     * Binds strictly to active awaiting snapshot identifier and verified outbound message.
     */
    public function markPromptIssued(
        Conversation $conversation,
        string $outboundMessageId,
        string $snapshotId,
        ?Carbon $issuedAt = null
    ): array {
        $pending = $this->getPending($conversation);
        if (! $pending || ($pending['state'] ?? '') !== self::STATE_AWAITING) {
            throw new InvalidArgumentException('No awaiting confirmation snapshot found to mark prompt issued.');
        }

        $activeSnapshotId = $pending['snapshot_id'] ?? null;
        if (empty($activeSnapshotId)) {
            throw new InvalidArgumentException('Active confirmation snapshot is missing a required snapshot identifier.');
        }

        if (empty($snapshotId) || $snapshotId !== $activeSnapshotId) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Snapshot identifier does not match active awaiting snapshot.');
        }

        if (empty($outboundMessageId)) {
            throw new InvalidArgumentException('Outbound checkout summary message ID is required to mark prompt issued.');
        }

        $msg = Message::find($outboundMessageId);
        if (! $msg) {
            throw new InvalidArgumentException('Referenced prompt message not found.');
        }

        if ((string) $msg->business_id !== (string) $conversation->business_id ||
            (string) $msg->conversation_id !== (string) $conversation->id) {
            throw new InvalidArgumentException('Prompt message belongs to another conversation.');
        }

        if ($msg->direction !== 'outbound') {
            throw new InvalidArgumentException('Prompt message must be an outbound message.');
        }

        if (! in_array($msg->status, ['sent', 'queued', 'delivered', 'read'], true)) {
            throw new InvalidArgumentException("Prompt message has unissued or failed status: {$msg->status}.");
        }

        // Verify outbound message metadata is linked to the active snapshot (boolean alone is rejected)
        $msgSnapId = $msg->metadata['checkout_summary_snapshot_id'] ?? null;
        if (empty($msgSnapId) || $msgSnapId !== $activeSnapshotId) {
            throw new InvalidArgumentException('UNVERIFIED_PROMPT_MESSAGE: Outbound message metadata is not linked to the active checkout snapshot.');
        }

        $issuedTime = ($issuedAt ?? now())->toIso8601String();
        $pending['prompt_issued'] = true;
        $pending['prompt_issued_at'] = $issuedTime;
        $pending['prompt_message_id'] = (string) $msg->id;
        $pending['prompt_snapshot_id'] = $activeSnapshotId;
        $pending['prompt_issuance_failed'] = false;

        $conv = $conversation->fresh() ?? $conversation;
        $metadata = $conv->metadata ?? [];
        $metadata['pending_order_confirmation'] = $pending;
        $conv->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;

        return $pending;
    }

    /**
     * Mark confirmation summary prompt issuance as failed (fail-closed guard).
     */
    public function markPromptIssuanceFailed(
        Conversation $conversation,
        ?string $outboundMessageId = null,
        ?string $snapshotId = null,
        ?string $reason = null
    ): array {
        $pending = $this->getPending($conversation);
        if (! $pending) {
            return [];
        }

        $activeSnapshotId = $pending['snapshot_id'] ?? null;
        if ($snapshotId !== null && $activeSnapshotId !== null && $snapshotId !== $activeSnapshotId) {
            return $pending;
        }

        $pending['prompt_issued'] = false;
        $pending['prompt_issued_at'] = null;
        $pending['prompt_message_id'] = $outboundMessageId;
        $pending['prompt_snapshot_id'] = null;
        $pending['prompt_issuance_failed'] = true;
        $pending['prompt_failure_reason'] = $reason;

        $conv = $conversation->fresh() ?? $conversation;
        $metadata = $conv->metadata ?? [];
        $metadata['pending_order_confirmation'] = $pending;
        $conv->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;

        return $pending;
    }

    /**
     * Validate whether a message is a legitimate inbound customer message.
     * Excludes staff, AI, system, or outbound messages consistently.
     */
    public function isValidCustomerMessage(Message $message, Conversation $conversation): bool
    {
        if ((string) $message->business_id !== (string) $conversation->business_id ||
            (string) $message->conversation_id !== (string) $conversation->id) {
            return false;
        }

        if ($message->direction !== 'inbound') {
            return false;
        }

        return in_array($message->sender_type, ['customer', 'client'], true);
    }

    /**
     * Get active pending order confirmation snapshot from conversation metadata.
     */
    public function getPending(Conversation $conversation): ?array
    {
        $conv = $conversation->fresh() ?? $conversation;
        $pending = $conv->metadata['pending_order_confirmation'] ?? null;
        if (! is_array($pending) || empty($pending['state'])) {
            return null;
        }

        $cartId = $pending['cart_id'] ?? null;
        if ($cartId) {
            $cart = Cart::whereKey($cartId)->first();
            if (! $cart || $cart->status !== 'active') {
                $pending['state'] = self::STATE_STALE;
                $pending['stale_reason'] = 'cart_is_not_active';
                $metadata = $conv->metadata ?? [];
                $metadata['pending_order_confirmation'] = $pending;
                $conv->update(['metadata' => $metadata]);
                $conversation->metadata = $metadata;

                return null;
            }
        }

        $conversation->metadata = $conv->metadata;

        return $pending;
    }

    /**
     * Check if text is an explicit affirmative confirmation under normalized allowlist rules.
     */
    public function isExplicitConfirmation(string $text): bool
    {
        // Explicit rejection strictly takes precedence: never interpret rejection as confirmation
        if ($this->isExplicitRejection($text)) {
            return false;
        }

        $normalized = $this->normalizeText($text);
        if ($normalized === '') {
            return false;
        }

        // Exact match on normalized text
        if (in_array($normalized, self::CONFIRMATION_ALLOWLIST, true)) {
            return true;
        }

        // Strip Pakistani conversational vocatives / honorifics: bhai, yaar, boss, sir, sahab, sahib, janab, bro
        $withoutHonorifics = trim(preg_replace('/\b(?:bhai|yaar|boss|sir|sahab|sahib|janab|bro)\b/iu', '', $normalized));
        $withoutHonorifics = trim(preg_replace('/\s+/', ' ', $withoutHonorifics));

        if ($withoutHonorifics !== '' && in_array($withoutHonorifics, self::CONFIRMATION_ALLOWLIST, true)) {
            return true;
        }

        // Anchored matching for short phrases like "yes confirm" or "ji place order" or "haan confirm"
        $targets = array_unique(array_filter([$normalized, $withoutHonorifics]));
        foreach ($targets as $target) {
            foreach (self::CONFIRMATION_ALLOWLIST as $allowed) {
                if (preg_match('/^(?:ji\s+|jee\s+|haa?n?\s+|yes\s+)?'.preg_quote($allowed, '/').'(?:\s+please|\s+shukriya|\s+thanks)?$/iu', $target)) {
                    return true;
                }
            }
        }

        // Check if any sub-clause in original raw text is an explicit confirmation (e.g. "bhai msla kia h.... confirm kr order")
        $clauses = array_filter(preg_split('/(?:[.!?\n;,\x{060C}\x{061B}]+|\.{2,})/u', $text));
        if (count($clauses) > 1) {
            foreach ($clauses as $clause) {
                $clauseNorm = $this->normalizeText($clause);
                if ($clauseNorm !== '' && $clauseNorm !== $normalized && $this->isExplicitConfirmation($clauseNorm)) {
                    return true;
                }
            }
        }

        // Check if text ends with a distinct, explicit multi-word confirmation command
        foreach (self::CONFIRMATION_ALLOWLIST as $allowed) {
            if (str_contains($allowed, 'confirm') || str_contains($allowed, 'place')) {
                if (str_ends_with($normalized, ' '.$allowed) || str_ends_with($withoutHonorifics, ' '.$allowed)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checkout-only confirmation aliases. Keep these out of the generic allowlist
     * so they cannot authorize item proposals or other non-checkout actions.
     */
    public function isExplicitFinalConfirmation(string $text): bool
    {
        if ($this->isExplicitConfirmation($text)) {
            return true;
        }

        return in_array($this->normalizeText($text), ['g', 'g yes', 'g krdo', 'g kardo', 'g kro', 'ye', 'yup'], true);
    }

    /**
     * Check if text is an explicit rejection or cancellation request.
     */
    public function isExplicitRejection(string $text): bool
    {
        $normalized = $this->normalizeText($text);
        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, self::REJECTION_ALLOWLIST, true)) {
            return true;
        }

        // Strip honorifics for rejection as well ("nahi bhai", "nahi yaar", "cancel kardo boss")
        $withoutHonorifics = trim(preg_replace('/\b(?:bhai|yaar|boss|sir|sahab|sahib|janab|bro)\b/iu', '', $normalized));
        $withoutHonorifics = trim(preg_replace('/\s+/', ' ', $withoutHonorifics));

        if ($withoutHonorifics !== '' && in_array($withoutHonorifics, self::REJECTION_ALLOWLIST, true)) {
            return true;
        }

        $targets = array_unique(array_filter([$normalized, $withoutHonorifics]));
        foreach ($targets as $target) {
            foreach (self::REJECTION_ALLOWLIST as $rejected) {
                if (preg_match('/^(?:ji\s+|jee\s+|haa?n?\s+)?'.preg_quote($rejected, '/').'(?:\s+please|\s+shukriya)?$/iu', $target)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Authorize a pending confirmation if valid, issued, and proven by an actual inbound customer message.
     */
    public function authorize(
        Conversation $conversation,
        ?string $confirmedByMessageId,
        Cart $cart,
        array $currentParams = [],
        bool $semanticToolDecision = false
    ): bool {
        $pending = $this->getPending($conversation);
        if (! $pending || ($pending['state'] ?? '') !== self::STATE_AWAITING) {
            return false;
        }

        // A pending item/variant clarification strictly blocks confirmation only if created after the confirmation was prepared
        $grounder = app(CustomerChoiceGrounder::class);
        $pendingClarification = $grounder->peekPendingClarification($conversation);
        if ($pendingClarification && (! empty($pendingClarification['is_valid']) || ($pendingClarification['_validity'] ?? '') === 'active')) {
            $clarificationCreatedAt = ! empty($pendingClarification['created_at']) ? Carbon::parse($pendingClarification['created_at']) : null;
            $snapshotCreatedAt = ! empty($pending['created_at']) ? Carbon::parse($pending['created_at']) : null;
            if ($clarificationCreatedAt && $snapshotCreatedAt && $clarificationCreatedAt->greaterThan($snapshotCreatedAt)) {
                return false;
            }
        }

        // Fail closed: confirmation cannot succeed before customer-facing summary is issued
        if (empty($pending['prompt_issued']) || empty($pending['prompt_issued_at']) || ! empty($pending['prompt_issuance_failed'])) {
            return false;
        }

        if (! empty($pending['snapshot_id']) && (empty($pending['prompt_snapshot_id']) || $pending['prompt_snapshot_id'] !== $pending['snapshot_id'])) {
            return false;
        }

        if (empty($confirmedByMessageId)) {
            return false;
        }

        // 1. Retrieve actual message from database
        $message = Message::find($confirmedByMessageId);
        if (! $message) {
            return false;
        }

        // 2. Validate legitimate inbound customer message
        if (! $this->isValidCustomerMessage($message, $conversation)) {
            return false;
        }

        // 3. Cannot be the preparation message
        if (! empty($pending['prepared_from_message_id']) && (string) $message->id === (string) $pending['prepared_from_message_id']) {
            return false;
        }

        // 4. Strict message ordering (accounting for DB timestamp precision without backward tolerances)
        $messageCreatedAt = Carbon::parse($message->created_at);

        if (! empty($pending['prepared_from_message_id'])) {
            $prepMessage = Message::find($pending['prepared_from_message_id']);
            if ($prepMessage) {
                $prepCreatedAt = Carbon::parse($prepMessage->created_at);
                if ($messageCreatedAt->lt($prepCreatedAt) && ! $messageCreatedAt->isSameSecond($prepCreatedAt)) {
                    return false;
                }
                if ($messageCreatedAt->isSameSecond($prepCreatedAt) && ! $this->isPersistedStrictlyAfter($message, $prepMessage)) {
                    return false;
                }
                if ($message->turn_sequence !== null && $prepMessage->turn_sequence !== null && $message->turn_sequence <= $prepMessage->turn_sequence) {
                    return false;
                }
            }
        }

        $preparedAt = Carbon::parse($pending['created_at']);
        if ($messageCreatedAt->lt($preparedAt) && ! $messageCreatedAt->isSameSecond($preparedAt)) {
            return false;
        }

        $promptIssuedAt = Carbon::parse($pending['prompt_issued_at']);
        if ($messageCreatedAt->lt($promptIssuedAt) && ! $messageCreatedAt->isSameSecond($promptIssuedAt)) {
            return false;
        }

        if (! empty($pending['prompt_message_id'])) {
            $promptMsg = Message::find($pending['prompt_message_id']);
            if ($promptMsg) {
                if (! in_array($promptMsg->status, ['sent', 'queued', 'delivered', 'read'], true)) {
                    return false;
                }
                if ((string) $message->id === (string) $promptMsg->id) {
                    return false;
                }
                $promptCreatedAt = Carbon::parse($promptMsg->created_at);
                if ($messageCreatedAt->lt($promptCreatedAt) && ! $messageCreatedAt->isSameSecond($promptCreatedAt)) {
                    return false;
                }
                if ($messageCreatedAt->isSameSecond($promptCreatedAt) && ! $this->isPersistedStrictlyAfter($message, $promptMsg)) {
                    return false;
                }
            }
        } elseif ($messageCreatedAt->isSameSecond($promptIssuedAt)) {
            // If prompt message ID is absent, cannot prove causality in same-second scenario
            return false;
        }

        // 5. Verify affirmative content
        if (! $semanticToolDecision && ! $this->isExplicitFinalConfirmation((string) $message->content)) {
            return false;
        }

        // 6. Complete checkout parameter comparison (MANDATORY: reject empty / partial params)
        if (empty($currentParams)) {
            return false;
        }

        $requiredKeys = ['fulfillment_type', 'payment_method', 'notes'];
        foreach ($requiredKeys as $rk) {
            if (! array_key_exists($rk, $currentParams)) {
                return false;
            }
        }

        $fulfillment = (string) $currentParams['fulfillment_type'];
        if ($fulfillment !== (string) ($pending['fulfillment_type'] ?? '')) {
            return false;
        }

        if ((string) $currentParams['payment_method'] !== (string) ($pending['payment_method'] ?? '')) {
            return false;
        }

        // Notes comparison with null/empty normalization
        $normCurrentNotes = trim((string) ($currentParams['notes'] ?? ''));
        $normPendingNotes = trim((string) ($pending['notes'] ?? ''));
        if ($normCurrentNotes !== $normPendingNotes) {
            return false;
        }

        // Fulfillment-specific comparison
        if ($fulfillment === 'delivery') {
            if (! array_key_exists('delivery_address', $currentParams) || ! array_key_exists('delivery_address_source', $currentParams)) {
                return false;
            }

            $currentAddr = trim((string) $currentParams['delivery_address']);
            $pendingAddr = trim((string) ($pending['delivery_address'] ?? ''));
            if ($currentAddr === '' || $this->normalizeText($currentAddr) !== $this->normalizeText($pendingAddr)) {
                return false;
            }

            $currentSource = $currentParams['delivery_address_source'];
            $pendingSource = $pending['delivery_address_source'] ?? null;
            if (empty($currentSource) || empty($pendingSource)) {
                return false;
            }

            if ($currentSource === $pendingSource) {
                // Exact source match
            } elseif ($currentSource === DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED) {
                // Verified workflow address matching original evidence
                $storedState = $conversation->metadata['delivery_address_state'] ?? null;
                $origSource = is_array($storedState) ? ($storedState['original_source'] ?? $storedState['source'] ?? null) : null;
                if (empty($origSource) || $origSource !== $pendingSource) {
                    return false;
                }
            } else {
                return false;
            }
        } else {
            // Pickup: consistently represent absence of delivery provenance
            $currentSource = $currentParams['delivery_address_source'] ?? null;
            if ($currentSource !== null && $currentSource !== 'pickup') {
                return false;
            }
        }

        // 7. Identity & Version checks
        if ((string) ($pending['business_id'] ?? '') !== (string) $conversation->business_id ||
            (string) ($pending['conversation_id'] ?? '') !== (string) $conversation->id) {
            return false;
        }

        if ((string) ($pending['cart_id'] ?? '') !== (string) $cart->id) {
            return false;
        }

        if ((int) ($pending['cart_version'] ?? 1) !== (int) ($cart->version ?? 1)) {
            return false;
        }

        if (($pending['cart_fingerprint'] ?? '') !== $this->calculateCartFingerprint($cart)) {
            return false;
        }

        // 8. Authoritative monetary totals check
        if (round((float) $cart->subtotal, 2) !== round((float) $pending['subtotal'], 2) ||
            round((float) $cart->discount, 2) !== round((float) $pending['discount'], 2)) {
            return false;
        }

        $expectedDeliveryFee = ($pending['fulfillment_type'] === 'pickup') ? 0.00 : round((float) $cart->delivery_fee, 2);
        if (round((float) ($pending['delivery_fee'] ?? 0.00), 2) !== $expectedDeliveryFee) {
            return false;
        }

        $expectedTotal = ($pending['fulfillment_type'] === 'pickup')
            ? max(0.00, round((float) $cart->subtotal - (float) $cart->discount, 2))
            : round((float) $cart->total, 2);
        if (round((float) ($pending['total'] ?? 0.00), 2) !== $expectedTotal) {
            return false;
        }

        $pending['state'] = self::STATE_AUTHORIZED;
        $pending['authorized'] = true;
        $pending['confirmed_by_message_id'] = (string) $message->id;
        $pending['consent_source'] = $semanticToolDecision ? 'model_tool_decision' : 'legacy_phrase_match';
        $pending['confirmed_at'] = now()->toIso8601String();

        $conv = $conversation->fresh() ?? $conversation;
        $metadata = $conv->metadata ?? [];
        $metadata['pending_order_confirmation'] = $pending;
        $conv->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;

        return true;
    }

    /**
     * Defense-in-depth assertion before RestaurantOrder creation.
     */
    public function assertAuthorizedForOrder(Conversation $conversation, Cart $cart, array $params = []): array
    {
        $pending = $this->getPending($conversation);

        if (! $pending) {
            throw new InvalidArgumentException('FINAL_CONFIRMATION_REQUIRED: Order placement requires explicit final customer confirmation.');
        }

        $grounder = app(CustomerChoiceGrounder::class);
        $pendingClarification = $grounder->peekPendingClarification($conversation);
        if ($pendingClarification && (! empty($pendingClarification['is_valid']) || ($pendingClarification['_validity'] ?? '') === 'active')) {
            $clarificationCreatedAt = ! empty($pendingClarification['created_at']) ? Carbon::parse($pendingClarification['created_at']) : null;
            $snapshotCreatedAt = ! empty($pending['created_at']) ? Carbon::parse($pending['created_at']) : null;
            if ($clarificationCreatedAt && $snapshotCreatedAt && $clarificationCreatedAt->greaterThan($snapshotCreatedAt)) {
                throw new InvalidArgumentException('PENDING_CLARIFICATION_ACTIVE: Cannot confirm order while item or variant clarification is pending.');
            }
        }

        if ((string) ($pending['business_id'] ?? '') !== (string) $conversation->business_id ||
            (string) ($pending['conversation_id'] ?? '') !== (string) $conversation->id) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Business or conversation identity mismatch.');
        }

        if ((string) ($pending['cart_id'] ?? '') !== (string) $cart->id) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Cart identity changed since final confirmation was prepared.');
        }

        if ((int) ($pending['cart_version'] ?? 1) !== (int) ($cart->version ?? 1)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Cart contents or quantities changed since final confirmation was prepared.');
        }

        if (($pending['cart_fingerprint'] ?? '') !== $this->calculateCartFingerprint($cart)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Cart line items, variants, add-ons, or instructions changed since final confirmation was prepared.');
        }

        if (empty($pending['prompt_issued']) || empty($pending['prompt_issued_at']) || ! empty($pending['prompt_issuance_failed'])) {
            throw new InvalidArgumentException('FINAL_CONFIRMATION_REQUIRED: Customer-facing confirmation summary has not been issued yet.');
        }

        if (! empty($pending['snapshot_id']) && (empty($pending['prompt_snapshot_id']) || $pending['prompt_snapshot_id'] !== $pending['snapshot_id'])) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Summary prompt was not issued for the active checkout snapshot.');
        }

        if (($pending['state'] ?? '') !== self::STATE_AUTHORIZED || empty($pending['authorized'])) {
            throw new InvalidArgumentException('FINAL_CONFIRMATION_REQUIRED: Customer final confirmation has not been authorized yet.');
        }

        // Mandatory parameters comparison
        $requiredKeys = ['fulfillment_type', 'payment_method', 'notes'];
        foreach ($requiredKeys as $rk) {
            if (! array_key_exists($rk, $params)) {
                throw new InvalidArgumentException("STALE_FINAL_CONFIRMATION: Required checkout parameter '{$rk}' missing.");
            }
        }

        if ($params['fulfillment_type'] !== $pending['fulfillment_type']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Fulfillment type changed.');
        }

        if ($params['payment_method'] !== $pending['payment_method']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Payment method changed.');
        }

        // Notes comparison with null/empty normalization
        $normParamsNotes = trim((string) ($params['notes'] ?? ''));
        $normPendingNotes = trim((string) ($pending['notes'] ?? ''));
        if ($normParamsNotes !== $normPendingNotes) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Customer notes changed since final confirmation was prepared.');
        }

        if ($pending['fulfillment_type'] === 'delivery') {
            if (! array_key_exists('delivery_address', $params) || $this->normalizeText((string) $params['delivery_address']) !== $this->normalizeText((string) $pending['delivery_address'])) {
                throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Delivery address changed or missing.');
            }

            if (! array_key_exists('delivery_address_source', $params)) {
                throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Delivery address source missing.');
            }

            $currentSource = $params['delivery_address_source'];
            $pendingSource = $pending['delivery_address_source'] ?? null;
            $sourceMatches = ($currentSource === $pendingSource);
            if (! $sourceMatches && $currentSource === DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED) {
                $storedState = $conversation->metadata['delivery_address_state'] ?? null;
                $origSource = is_array($storedState) ? ($storedState['original_source'] ?? $storedState['source'] ?? null) : null;
                $sourceMatches = (! empty($origSource) && $origSource === $pendingSource);
            }

            if (! $sourceMatches) {
                throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Delivery address source changed or missing.');
            }
        } else {
            // Pickup: consistently represent absence of delivery provenance
            $currentSource = $params['delivery_address_source'] ?? null;
            if ($currentSource !== null && $currentSource !== 'pickup') {
                throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Delivery address source must be absent for pickup orders.');
            }
        }

        if (round((float) $cart->subtotal, 2) !== round((float) $pending['subtotal'], 2) ||
            round((float) $cart->discount, 2) !== round((float) $pending['discount'], 2)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Authoritative cart totals do not match confirmed summary.');
        }

        $expectedDeliveryFee = ($pending['fulfillment_type'] === 'pickup') ? 0.00 : round((float) $cart->delivery_fee, 2);
        if (round((float) ($pending['delivery_fee'] ?? 0.00), 2) !== $expectedDeliveryFee) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Authoritative delivery fee does not match confirmed summary.');
        }

        $expectedTotal = ($pending['fulfillment_type'] === 'pickup')
            ? max(0.00, round((float) $cart->subtotal - (float) $cart->discount, 2))
            : round((float) $cart->total, 2);
        if (round((float) ($pending['total'] ?? 0.00), 2) !== $expectedTotal) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Authoritative total does not match confirmed summary.');
        }

        // Verify confirmed message record
        $msgId = $pending['confirmed_by_message_id'] ?? null;
        if (empty($msgId)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Missing confirmation message reference.');
        }

        $message = Message::find($msgId);
        if (! $message) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Referenced confirmation message not found.');
        }

        if (! $this->isValidCustomerMessage($message, $conversation)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message is not a legitimate inbound customer message.');
        }

        if (! empty($pending['prepared_from_message_id']) && (string) $message->id === (string) $pending['prepared_from_message_id']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message cannot be the preparation message.');
        }

        $messageCreatedAt = Carbon::parse($message->created_at);

        if (! empty($pending['prepared_from_message_id'])) {
            $prepMessage = Message::find($pending['prepared_from_message_id']);
            if ($prepMessage) {
                $prepCreatedAt = Carbon::parse($prepMessage->created_at);
                if ($messageCreatedAt->lt($prepCreatedAt) && ! $messageCreatedAt->isSameSecond($prepCreatedAt)) {
                    throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message was created before checkout preparation message.');
                }
                if ($messageCreatedAt->isSameSecond($prepCreatedAt) && ! $this->isPersistedStrictlyAfter($message, $prepMessage)) {
                    throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message was created before checkout preparation message.');
                }
                if ($message->turn_sequence !== null && $prepMessage->turn_sequence !== null && $message->turn_sequence <= $prepMessage->turn_sequence) {
                    throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message turn sequence is not after preparation message.');
                }
            }
        }

        $preparedAt = Carbon::parse($pending['created_at']);
        if ($messageCreatedAt->lt($preparedAt) && ! $messageCreatedAt->isSameSecond($preparedAt)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message was created before checkout snapshot was prepared.');
        }

        $promptIssuedAt = Carbon::parse($pending['prompt_issued_at']);
        if ($messageCreatedAt->lt($promptIssuedAt) && ! $messageCreatedAt->isSameSecond($promptIssuedAt)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message was created before summary prompt was issued.');
        }

        if (! empty($pending['prompt_message_id'])) {
            $promptMsg = Message::find($pending['prompt_message_id']);
            if ($promptMsg) {
                if (! in_array($promptMsg->status, ['sent', 'queued', 'delivered', 'read'], true)) {
                    throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation prompt message was not successfully queued or sent.');
                }
                if ((string) $message->id === (string) $promptMsg->id) {
                    throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message cannot be the prompt message.');
                }
                $promptCreatedAt = Carbon::parse($promptMsg->created_at);
                if ($messageCreatedAt->lt($promptCreatedAt) && ! $messageCreatedAt->isSameSecond($promptCreatedAt)) {
                    throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message was created before prompt message.');
                }
                if ($messageCreatedAt->isSameSecond($promptCreatedAt) && ! $this->isPersistedStrictlyAfter($message, $promptMsg)) {
                    throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message was created before prompt message.');
                }
            }
        } elseif ($messageCreatedAt->isSameSecond($promptIssuedAt)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Cannot prove causality in same-second scenario without prompt message ID.');
        }

        if (($pending['consent_source'] ?? null) !== 'model_tool_decision'
            && ! $this->isExplicitFinalConfirmation((string) $message->content)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message does not contain affirmative consent.');
        }

        return $pending;
    }

    /**
     * Consume / clear pending confirmation state after order creation or explicit rejection.
     */
    public function clear(Conversation $conversation): void
    {
        $metadata = $conversation->metadata ?? [];
        unset($metadata['pending_order_confirmation']);
        $conversation->update(['metadata' => $metadata]);
    }

    /**
     * Discard a pending checkout only for a later, genuine customer turn.
     * The conversational decision comes from the tool call, not text matching.
     */
    public function decline(Conversation $conversation, ?string $messageId): bool
    {
        $pending = $this->getPending($conversation);
        if (! $pending || ($pending['state'] ?? '') !== self::STATE_AWAITING
            || empty($pending['prompt_issued']) || empty($pending['prompt_issued_at'])
            || empty($messageId)) {
            return false;
        }

        $message = Message::find($messageId);
        if (! $message || ! $this->isValidCustomerMessage($message, $conversation)
            || (string) ($pending['prepared_from_message_id'] ?? '') === (string) $message->id) {
            return false;
        }

        $promptMessage = ! empty($pending['prompt_message_id'])
            ? Message::find($pending['prompt_message_id'])
            : null;
        if (! $promptMessage || ! in_array($promptMessage->status, ['sent', 'queued', 'delivered', 'read'], true)) {
            return false;
        }

        $messageCreatedAt = Carbon::parse($message->created_at);
        $promptCreatedAt = Carbon::parse($promptMessage->created_at);
        if ($messageCreatedAt->lt($promptCreatedAt)
            || ($messageCreatedAt->isSameSecond($promptCreatedAt)
                && ! $this->isPersistedStrictlyAfter($message, $promptMessage))) {
            return false;
        }

        $this->clear($conversation);

        return true;
    }

    /**
     * Safely format confirmation required response array for tool returns / LLM (without token).
     */
    public function formatConfirmationRequiredResponse(array $pending): array
    {
        $cart = ! empty($pending['cart_id'])
            ? Cart::with('items')->find($pending['cart_id'])
            : null;
        $items = $cart?->items->map(fn ($item) => [
            'name' => (string) $item->item_name_snapshot,
            'variant' => $item->variant_name_snapshot,
            'quantity' => (int) $item->quantity,
            'unit_price' => (float) $item->unit_price,
            'line_total' => (float) $item->line_total,
            'add_ons' => $item->add_ons_snapshot ?? [],
        ])->values()->all() ?? [];

        return [
            'success' => false,
            'error' => 'FINAL_CONFIRMATION_REQUIRED',
            'confirmation_required' => true,
            'snapshot_id' => $pending['snapshot_id'] ?? null,
            'subtotal' => (float) ($pending['subtotal'] ?? 0),
            'delivery_fee' => (float) ($pending['delivery_fee'] ?? 0),
            'discount' => (float) ($pending['discount'] ?? 0),
            'total' => (float) ($pending['total'] ?? 0),
            'fulfillment_type' => $pending['fulfillment_type'] ?? 'delivery',
            'delivery_address' => $pending['delivery_address'] ?? null,
            'delivery_address_source' => $pending['delivery_address_source'] ?? null,
            'payment_method' => $pending['payment_method'] ?? 'cod',
            'items' => $items,
            'message' => 'FINAL CONFIRMATION REQUIRED: Present the verified summary facts and ask for explicit customer consent in your own words before calling Create_Order again.',
        ];
    }

    /**
     * Sanitize snapshot for exposure in outbound message metadata or API responses.
     * Guarantees confirmation_token and internal authorization secrets are NEVER exposed.
     */
    public function sanitizeSnapshotForExposure(array $snapshot): array
    {
        return [
            'state' => $snapshot['state'] ?? self::STATE_AWAITING,
            'cart_id' => $snapshot['cart_id'] ?? null,
            'cart_version' => $snapshot['cart_version'] ?? null,
            'subtotal' => (float) ($snapshot['subtotal'] ?? 0),
            'delivery_fee' => (float) ($snapshot['delivery_fee'] ?? 0),
            'discount' => (float) ($snapshot['discount'] ?? 0),
            'total' => (float) ($snapshot['total'] ?? 0),
            'fulfillment_type' => $snapshot['fulfillment_type'] ?? 'delivery',
            'delivery_address' => $snapshot['delivery_address'] ?? null,
            'delivery_address_source' => $snapshot['delivery_address_source'] ?? null,
            'payment_method' => $snapshot['payment_method'] ?? 'cod',
            'notes' => $snapshot['notes'] ?? null,
            'created_at' => $snapshot['created_at'] ?? null,
        ];
    }

    /**
     * Verify that a candidate message was authoritatively persisted strictly after a prior message.
     * Handles same-second timestamps using monotonic database insertion sequence.
     */
    public function isPersistedStrictlyAfter(Message $message, Message $priorMessage): bool
    {
        if ((string) $message->id === (string) $priorMessage->id) {
            return false;
        }

        $msgCreated = Carbon::parse($message->created_at);
        $priorCreated = Carbon::parse($priorMessage->created_at);

        if ($msgCreated->gt($priorCreated)) {
            return true;
        }

        if ($msgCreated->lt($priorCreated)) {
            return false;
        }

        // Same timestamp down to second/subsecond resolution: check database rowid
        try {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'sqlite') {
                $msgRowid = DB::scalar('SELECT rowid FROM messages WHERE id = ?', [(string) $message->id]);
                $priorRowid = DB::scalar('SELECT rowid FROM messages WHERE id = ?', [(string) $priorMessage->id]);
                if ($msgRowid !== null && $priorRowid !== null) {
                    return ((int) $msgRowid) > ((int) $priorRowid);
                }
            }
        } catch (\Throwable) {
            // Fallback if rowid is unavailable
        }

        return (string) $message->id !== (string) $priorMessage->id;
    }

    private function normalizeText(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }
}
