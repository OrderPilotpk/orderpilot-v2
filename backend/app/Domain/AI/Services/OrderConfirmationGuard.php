<?php

namespace App\Domain\AI\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OrderConfirmationGuard
{
    public const STATE_AWAITING = 'awaiting_final_confirmation';
    public const STATE_AUTHORIZED = 'authorized';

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
        'order confirm kardo',
        'confirm kar do',
        'confirm kardo',
        'order place kar do',
        'order place kardo',
        'place kardo',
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
        'sahi hai',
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

        $snapshot = [
            'state' => self::STATE_AWAITING,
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
            'authorized' => false,
            'confirmed_by_message_id' => null,
            'confirmed_at' => null,
        ];

        $conv = $conversation->fresh() ?? $conversation;
        $metadata = $conv->metadata ?? [];
        $metadata['pending_order_confirmation'] = $snapshot;
        $conv->update(['metadata' => $metadata]);
        $conversation->metadata = $metadata;

        return $snapshot;
    }

    /**
     * Get active pending order confirmation snapshot from conversation metadata.
     */
    public function getPending(Conversation $conversation): ?array
    {
        $pending = $conversation->metadata['pending_order_confirmation'] ?? null;
        if (! is_array($pending) || empty($pending['state'])) {
            return null;
        }

        return $pending;
    }

    /**
     * Check if text is an explicit affirmative confirmation under normalized allowlist rules.
     */
    public function isExplicitConfirmation(string $text): bool
    {
        $normalized = $this->normalizeText($text);
        if ($normalized === '') {
            return false;
        }

        // Exact match
        if (in_array($normalized, self::CONFIRMATION_ALLOWLIST, true)) {
            return true;
        }

        // Anchored matching for short phrases like "yes confirm" or "ji place order" or "haan confirm"
        foreach (self::CONFIRMATION_ALLOWLIST as $allowed) {
            if (preg_match('/^(?:ji\s+|jee\s+|haa?n?\s+|yes\s+)?'.preg_quote($allowed, '/').'(?:\s+please|\s+shukriya|\s+thanks)?$/iu', $normalized)) {
                return true;
            }
        }

        return false;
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

        foreach (self::REJECTION_ALLOWLIST as $rejected) {
            if (preg_match('/^(?:ji\s+|jee\s+|haa?n?\s+)?'.preg_quote($rejected, '/').'(?:\s+please|\s+shukriya)?$/iu', $normalized)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Authorize a pending confirmation if valid and proven by an actual inbound customer message.
     */
    public function authorize(
        Conversation $conversation,
        ?string $confirmedByMessageId,
        Cart $cart,
        array $currentParams = []
    ): bool {
        $pending = $this->getPending($conversation);
        if (! $pending || ($pending['state'] ?? '') !== self::STATE_AWAITING) {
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

        // 2. Verify tenant & conversation scope
        if ((string) $message->business_id !== (string) $conversation->business_id ||
            (string) $message->conversation_id !== (string) $conversation->id) {
            return false;
        }

        // 3. Verify direction is inbound and sender is customer
        if ($message->direction !== 'inbound' || ! in_array($message->sender_type, ['customer', 'client'], true)) {
            return false;
        }

        // 4. Verify message was received after confirmation preparation
        $preparedAt = Carbon::parse($pending['created_at']);
        $messageCreatedAt = Carbon::parse($message->created_at);
        if ($messageCreatedAt->lt($preparedAt->subSeconds(2))) {
            return false;
        }

        // Cannot be the same message from which confirmation was prepared
        if (! empty($pending['prepared_from_message_id']) && (string) $message->id === (string) $pending['prepared_from_message_id']) {
            return false;
        }

        // 5. Verify affirmative content
        if (! $this->isExplicitConfirmation((string) $message->content)) {
            return false;
        }

        // 6. Complete checkout state validation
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

        if (! empty($currentParams)) {
            if (array_key_exists('fulfillment_type', $currentParams) && $currentParams['fulfillment_type'] !== $pending['fulfillment_type']) {
                return false;
            }
            if (array_key_exists('payment_method', $currentParams) && $currentParams['payment_method'] !== $pending['payment_method']) {
                return false;
            }
            if (array_key_exists('delivery_address', $currentParams) && $currentParams['delivery_address'] !== $pending['delivery_address']) {
                return false;
            }
            if (array_key_exists('delivery_address_source', $currentParams)) {
                $sourceMatches = ($currentParams['delivery_address_source'] === $pending['delivery_address_source'])
                    || ($currentParams['delivery_address_source'] === DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED && ! empty($pending['delivery_address_source']));
                if (! $sourceMatches) {
                    return false;
                }
            }
            if (array_key_exists('notes', $currentParams) && $currentParams['notes'] !== $pending['notes']) {
                return false;
            }
        }

        // Authoritative monetary totals check
        if ((float) $cart->subtotal !== (float) $pending['subtotal'] ||
            (float) $cart->discount !== (float) $pending['discount']) {
            return false;
        }

        $expectedDeliveryFee = ($pending['fulfillment_type'] === 'pickup') ? 0.00 : (float) $cart->delivery_fee;
        if ((float) ($pending['delivery_fee'] ?? 0.00) !== $expectedDeliveryFee) {
            return false;
        }

        $expectedTotal = ($pending['fulfillment_type'] === 'pickup')
            ? max(0.00, round((float) $cart->subtotal - (float) $cart->discount, 2))
            : (float) $cart->total;
        if ((float) ($pending['total'] ?? 0.00) !== $expectedTotal) {
            return false;
        }

        $pending['state'] = self::STATE_AUTHORIZED;
        $pending['authorized'] = true;
        $pending['confirmed_by_message_id'] = (string) $message->id;
        $pending['confirmed_at'] = now()->toIso8601String();

        $metadata = $conversation->metadata ?? [];
        $metadata['pending_order_confirmation'] = $pending;
        $conversation->update(['metadata' => $metadata]);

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

        if (! array_key_exists('fulfillment_type', $params) || $params['fulfillment_type'] !== $pending['fulfillment_type']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Fulfillment type changed or missing.');
        }

        if (! array_key_exists('payment_method', $params) || $params['payment_method'] !== $pending['payment_method']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Payment method changed or missing.');
        }

        if ($pending['fulfillment_type'] === 'delivery') {
            if (! array_key_exists('delivery_address', $params) || $params['delivery_address'] !== $pending['delivery_address']) {
                throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Delivery address changed or missing.');
            }

            $sourceMatches = array_key_exists('delivery_address_source', $params)
                && (($params['delivery_address_source'] === $pending['delivery_address_source'])
                    || ($params['delivery_address_source'] === DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED && ! empty($pending['delivery_address_source'])));
            if (! $sourceMatches) {
                throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Delivery address source changed or missing.');
            }
        }

        if (array_key_exists('notes', $params) && $params['notes'] !== $pending['notes']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Customer notes changed since final confirmation was prepared.');
        }

        if ((float) $cart->subtotal !== (float) $pending['subtotal'] ||
            (float) $cart->discount !== (float) $pending['discount']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Authoritative cart totals do not match confirmed summary.');
        }

        $expectedDeliveryFee = ($pending['fulfillment_type'] === 'pickup') ? 0.00 : (float) $cart->delivery_fee;
        if ((float) ($pending['delivery_fee'] ?? 0.00) !== $expectedDeliveryFee) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Authoritative delivery fee does not match confirmed summary.');
        }

        $expectedTotal = ($pending['fulfillment_type'] === 'pickup')
            ? max(0.00, round((float) $cart->subtotal - (float) $cart->discount, 2))
            : (float) $cart->total;
        if ((float) ($pending['total'] ?? 0.00) !== $expectedTotal) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Authoritative total does not match confirmed summary.');
        }

        if (($pending['state'] ?? '') !== self::STATE_AUTHORIZED || empty($pending['authorized'])) {
            throw new InvalidArgumentException('FINAL_CONFIRMATION_REQUIRED: Customer final confirmation has not been authorized yet.');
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

        if ((string) $message->business_id !== (string) $conversation->business_id ||
            (string) $message->conversation_id !== (string) $conversation->id) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message belongs to another conversation.');
        }

        if ($message->direction !== 'inbound' || $message->sender_type !== 'customer') {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message is not an inbound customer message.');
        }

        if (Carbon::parse($message->created_at)->lt(Carbon::parse($pending['created_at'])->subSeconds(2))) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Confirmation message was created before checkout snapshot was prepared.');
        }

        if (! $this->isExplicitConfirmation((string) $message->content)) {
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
     * Safely format confirmation required response array for tool returns / LLM (without token).
     */
    public function formatConfirmationRequiredResponse(array $pending): array
    {
        return [
            'success' => false,
            'error' => 'FINAL_CONFIRMATION_REQUIRED',
            'confirmation_required' => true,
            'subtotal' => (float) ($pending['subtotal'] ?? 0),
            'delivery_fee' => (float) ($pending['delivery_fee'] ?? 0),
            'discount' => (float) ($pending['discount'] ?? 0),
            'total' => (float) ($pending['total'] ?? 0),
            'fulfillment_type' => $pending['fulfillment_type'] ?? 'delivery',
            'delivery_address' => $pending['delivery_address'] ?? null,
            'delivery_address_source' => $pending['delivery_address_source'] ?? null,
            'payment_method' => $pending['payment_method'] ?? 'cod',
            'message' => 'FINAL CONFIRMATION REQUIRED: Please show the customer their complete order summary (subtotal, delivery fee, payment method, delivery address if applicable, total) and ask for explicit confirmation (e.g. "Kya main aap ka order confirm kar doon?") before calling Create_Order.',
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

    private function normalizeText(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }
}
