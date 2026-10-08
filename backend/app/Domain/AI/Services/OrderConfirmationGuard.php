<?php

namespace App\Domain\AI\Services;

use App\Models\Cart;
use App\Models\Conversation;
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
     * Prepare an explicit awaiting-final-confirmation state snapshot in conversation metadata.
     */
    public function prepare(Conversation $conversation, Cart $cart, array $params, ?string $preparedFromMessageId = null): array
    {
        $subtotal = (float) ($params['subtotal'] ?? $cart->subtotal);
        $deliveryFee = (float) ($params['delivery_fee'] ?? $cart->delivery_fee);
        $discount = (float) ($params['discount'] ?? $cart->discount);
        $total = (float) ($params['total'] ?? $cart->total);
        $fulfillmentType = (string) ($params['fulfillment_type'] ?? 'delivery');
        $deliveryAddress = $params['delivery_address'] ?? null;
        $deliveryAddressSource = $params['delivery_address_source'] ?? null;
        $paymentMethod = (string) ($params['payment_method'] ?? 'cod');
        $notes = $params['notes'] ?? null;

        $snapshot = [
            'state' => self::STATE_AWAITING,
            'confirmation_token' => Str::random(32),
            'cart_id' => (string) $cart->id,
            'cart_version' => (int) ($cart->version ?? 1),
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

        $metadata = $conversation->metadata ?? [];
        $metadata['pending_order_confirmation'] = $snapshot;
        $conversation->update(['metadata' => $metadata]);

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

        // Anchored matching for short phrases like "yes confirm" or "ji place order"
        foreach (self::CONFIRMATION_ALLOWLIST as $allowed) {
            if (preg_match('/^(?:ji\s+|haa?\s+)?'.preg_quote($allowed, '/').'(?:\s+please|\s+shukriya|\s+thanks)?$/iu', $normalized)) {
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
            if (preg_match('/^(?:ji\s+)?'.preg_quote($rejected, '/').'(?:\s+please|\s+shukriya)?$/iu', $normalized)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Authorize a pending confirmation if valid and matching active cart/workflow state.
     */
    public function authorize(Conversation $conversation, ?string $confirmedByMessageId, Cart $cart, array $currentParams = []): bool
    {
        $pending = $this->getPending($conversation);
        if (! $pending || ($pending['state'] ?? '') !== self::STATE_AWAITING) {
            return false;
        }

        if ((string) ($pending['cart_id'] ?? '') !== (string) $cart->id) {
            return false;
        }

        if ((int) ($pending['cart_version'] ?? 1) !== (int) ($cart->version ?? 1)) {
            return false;
        }

        if (! empty($currentParams)) {
            if (isset($currentParams['fulfillment_type']) && $currentParams['fulfillment_type'] !== $pending['fulfillment_type']) {
                return false;
            }
            if (isset($currentParams['payment_method']) && $currentParams['payment_method'] !== $pending['payment_method']) {
                return false;
            }
        }

        $pending['state'] = self::STATE_AUTHORIZED;
        $pending['authorized'] = true;
        $pending['confirmed_by_message_id'] = $confirmedByMessageId;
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

        if ((string) ($pending['cart_id'] ?? '') !== (string) $cart->id) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Cart identity changed since final confirmation was prepared.');
        }

        if ((int) ($pending['cart_version'] ?? 1) !== (int) ($cart->version ?? 1)) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Cart contents or quantities changed since final confirmation was prepared.');
        }

        if (isset($params['fulfillment_type']) && $params['fulfillment_type'] !== $pending['fulfillment_type']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Fulfillment type changed since final confirmation was prepared.');
        }

        if (isset($params['payment_method']) && $params['payment_method'] !== $pending['payment_method']) {
            throw new InvalidArgumentException('STALE_FINAL_CONFIRMATION: Payment method changed since final confirmation was prepared.');
        }

        if (($pending['state'] ?? '') !== self::STATE_AUTHORIZED || empty($pending['authorized'])) {
            throw new InvalidArgumentException('FINAL_CONFIRMATION_REQUIRED: Customer final confirmation has not been authorized yet.');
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

    private function normalizeText(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
        return trim(preg_replace('/\s+/', ' ', $text));
    }
}
