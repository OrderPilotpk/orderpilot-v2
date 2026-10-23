<?php

namespace App\Domain\Agent\Restaurant;

use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\RestaurantOrder;
use App\Services\BusinessPaymentMethodService;
use App\Services\DeliveryZoneService;
use Illuminate\Support\Facades\DB;

/**
 * Owns the live restaurant-order transaction for a conversation. Every change
 * runs in one database transaction under row locks, bumps the transaction
 * version and supersedes any outstanding confirmation request, so a summary can
 * only ever be confirmed for the exact state it described.
 */
class OrderDraftService
{
    public function __construct(
        private readonly RestaurantCartService $carts,
        private readonly DeliveryZoneService $zones,
        private readonly BusinessPaymentMethodService $payments,
    ) {}

    public function live(string $conversationId, bool $lock = false): ?AgentTransaction
    {
        $query = AgentTransaction::where('conversation_id', $conversationId)
            ->where('type', AgentTransaction::TYPE_RESTAURANT_ORDER)
            ->where('active_key', AgentTransaction::ACTIVE);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * The order most recently placed through the agent in this conversation, so a
     * repeated confirmation can be answered from backend facts.
     *
     * @return array<string, mixed>|null
     */
    public function lastPlaced(string $conversationId): ?array
    {
        $orderId = AgentTransaction::where('conversation_id', $conversationId)
            ->where('type', AgentTransaction::TYPE_RESTAURANT_ORDER)
            ->where('state', AgentTransaction::STATE_COMMITTED)
            ->whereNotNull('committed_order_id')
            ->latest('updated_at')
            ->value('committed_order_id');
        $order = $orderId ? RestaurantOrder::where('conversation_id', $conversationId)->find($orderId) : null;

        return $order === null ? null : [
            'order_number' => $order->order_number,
            'status' => $order->status,
            'total' => (float) $order->total,
            'placed_at' => $order->created_at?->toIso8601String(),
        ];
    }

    /**
     * Apply a change to the live transaction (creating it if needed).
     *
     * @param  callable(AgentTransaction, Cart): void  $change
     *
     * @throws DraftChangeRejected
     */
    public function mutate(ToolContext $context, callable $change): AgentTransaction
    {
        return DB::transaction(function () use ($context, $change) {
            // Serialises creation of the live transaction for this conversation.
            Conversation::whereKey($context->conversationId())->where('business_id', $context->businessId())->lockForUpdate()->firstOrFail();

            if ($context->inboundMessageId !== null && AgentConfirmationRequest::where('consumed_by_message_id', $context->inboundMessageId)->exists()) {
                throw new DraftChangeRejected('ORDER_ALREADY_PLACED', 'An order was just placed from this message. Any further changes need a new message from the customer.');
            }

            $transaction = $this->live($context->conversationId(), true) ?? AgentTransaction::create([
                'business_id' => $context->businessId(),
                'conversation_id' => $context->conversationId(),
                'type' => AgentTransaction::TYPE_RESTAURANT_ORDER,
                'state' => AgentTransaction::STATE_OPEN,
                'version' => 1,
                'active_key' => AgentTransaction::ACTIVE,
            ]);

            $cart = $this->cartFor($transaction, $context);
            $change($transaction, $cart);

            $this->supersedeConfirmations($transaction);
            $transaction->forceFill([
                'state' => AgentTransaction::STATE_OPEN,
                'version' => $transaction->version + 1,
            ])->save();

            return $transaction->fresh();
        });
    }

    /**
     * Customer reset (clear, /reset, start over, new order): closes the current
     * draft and its summaries, then rolls the session over exactly as the existing
     * bot does (active cart abandoned, session context restarted). Committed
     * orders, payments, the customer and kernel ownership are untouched. Locks the
     * conversation first, then the transaction, like every other writer.
     */
    public function resetSession(Conversation $conversation): void
    {
        DB::transaction(function () use ($conversation) {
            $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            if ($transaction = $this->live((string) $locked->id, true)) {
                $this->supersedeConfirmations($transaction);
                $transaction->forceFill([
                    'state' => AgentTransaction::STATE_CANCELLED,
                    'active_key' => null,
                    'version' => $transaction->version + 1,
                ])->save();
            }
            // Defensive: no summary of this conversation stays confirmable after a reset.
            AgentConfirmationRequest::where('conversation_id', $locked->id)
                ->where('active_key', AgentTransaction::ACTIVE)
                ->update(['status' => AgentConfirmationRequest::STATUS_SUPERSEDED, 'active_key' => null, 'updated_at' => now()]);

            app(ConversationSessionManager::class)->performSessionRollover($locked, now());
            $conversation->metadata = $locked->metadata;
        });
    }

    public function supersedeConfirmations(AgentTransaction $transaction, string $status = AgentConfirmationRequest::STATUS_SUPERSEDED): void
    {
        AgentConfirmationRequest::where('transaction_id', $transaction->id)
            ->where('active_key', AgentTransaction::ACTIVE)
            ->update(['status' => $status, 'active_key' => null, 'updated_at' => now()]);
    }

    /**
     * Authoritative view of the draft: lines from the cart, totals priced by the
     * backend for the selected fulfillment and address.
     *
     * @return array<string, mixed>
     */
    public function snapshot(AgentTransaction $transaction, Business $business): array
    {
        $cart = $transaction->cart_id ? Cart::with('items')->find($transaction->cart_id) : null;
        $items = $cart?->status === 'active' ? $cart->items->sortBy('created_at')->values() : collect();

        $lines = $items->map(fn ($item) => [
            'line_id' => (string) $item->id,
            'kind' => $item->menu_deal_id ? 'deal' : 'item',
            'menu_item_id' => $item->menu_item_id,
            'deal_id' => $item->menu_deal_id,
            'name' => (string) $item->item_name_snapshot,
            'variant' => $item->variant_name_snapshot,
            'variant_id' => $item->variant_id,
            'quantity' => (int) $item->quantity,
            'unit_price' => round((float) $item->unit_price, 2),
            'add_ons' => array_values(array_map(fn ($a) => [
                'add_on_id' => (string) ($a['id'] ?? ''),
                'name' => (string) ($a['name'] ?? ''),
                'quantity' => (int) ($a['quantity'] ?? 1),
                'price' => round((float) ($a['price'] ?? 0), 2),
            ], (array) ($item->add_ons_snapshot ?? []))),
            'line_total' => round((float) $item->line_total, 2),
            'notes' => trim((string) $item->special_instructions) !== '' ? trim((string) $item->special_instructions) : null,
        ])->all();

        $subtotal = round(array_sum(array_column($lines, 'line_total')), 2);
        $discount = round((float) ($cart?->discount ?? 0), 2);

        $delivery = null;
        $deliveryFee = null;
        if ($transaction->fulfillment_type === 'pickup') {
            $deliveryFee = 0.0;
        } elseif ($transaction->fulfillment_type === 'delivery' && $transaction->delivery_address) {
            $quote = $this->zones->quote($business, $transaction->delivery_address);
            $delivery = [
                'eligible' => $quote['is_eligible'] ?? null,
                'area' => $quote['matched_zone_name'] ?? null,
                'fee' => $quote['fee'] ?? null,
                'min_order' => $quote['min_order'] ?? null,
                'reason' => $quote['reason'] ?? null,
            ];
            $deliveryFee = ($quote['is_eligible'] ?? true) === false || $quote['fee'] === null ? null : round((float) $quote['fee'], 2);
        }

        $total = $deliveryFee === null ? null : max(0.0, round($subtotal + $deliveryFee - $discount, 2));

        return [
            'transaction_id' => (string) $transaction->id,
            'version' => (int) $transaction->version,
            'state' => $transaction->state,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'fulfillment_type' => $transaction->fulfillment_type,
            'delivery_address' => $transaction->fulfillment_type === 'delivery' ? $transaction->delivery_address : null,
            'delivery' => $delivery,
            'delivery_fee' => $deliveryFee,
            'total' => $total,
            'payment_method' => $transaction->payment_method,
            // Display name only; the canonical code above is what is stored, verified and paid.
            'payment_method_name' => $transaction->fulfillment_type === 'pickup' && $transaction->payment_method === 'cod'
                ? 'Cash on Pickup'
                : $this->paymentName($business, $transaction->payment_method),
            'currency' => (string) ($business->currency ?? 'PKR'),
        ];
    }

    /** @return array<int, string> What still has to be chosen before checkout. */
    public function missing(array $snapshot): array
    {
        $missing = [];
        if ($snapshot['lines'] === []) {
            $missing[] = 'items';
        }
        if ($snapshot['fulfillment_type'] === null) {
            $missing[] = 'fulfillment_type';
        }
        if ($snapshot['fulfillment_type'] === 'delivery') {
            if (empty($snapshot['delivery_address'])) {
                $missing[] = 'delivery_address';
            } elseif (($snapshot['delivery']['eligible'] ?? null) === false || $snapshot['delivery_fee'] === null) {
                $missing[] = 'deliverable_address';
            }
        }
        if ($snapshot['payment_method'] === null) {
            $missing[] = 'payment_method';
        }

        return $missing;
    }

    /** Content hash of everything the customer is asked to agree to. */
    public function fingerprint(array $snapshot): string
    {
        $lines = array_map(fn (array $l) => [
            $l['line_id'], $l['menu_item_id'], $l['deal_id'], $l['variant_id'], $l['quantity'], $l['unit_price'],
            array_map(fn ($a) => [$a['add_on_id'], $a['quantity'], $a['price']], $l['add_ons']),
            $l['line_total'],
            $l['notes'] ?? null,
        ], $snapshot['lines']);
        usort($lines, fn ($a, $b) => strcmp((string) $a[0], (string) $b[0]));

        return hash('sha256', json_encode([
            $lines, $snapshot['subtotal'], $snapshot['discount'], $snapshot['delivery_fee'], $snapshot['total'],
            $snapshot['fulfillment_type'], $snapshot['delivery_address'], $snapshot['payment_method'],
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array<int, string> */
    public function enabledFulfillmentTypes(Business $business): array
    {
        $metadata = $business->metadata ?? [];
        $types = [];
        if (! array_key_exists('delivery_enabled', $metadata) || (bool) $metadata['delivery_enabled']) {
            $types[] = 'delivery';
        }
        $pickup = array_key_exists('takeaway_enabled', $metadata)
            ? (bool) $metadata['takeaway_enabled']
            : (! array_key_exists('pickup_enabled', $metadata) || (bool) $metadata['pickup_enabled']);
        if ($pickup) {
            $types[] = 'pickup';
        }

        return $types;
    }

    /** @return array<int, array{code: string, name: string}> */
    public function enabledPaymentMethods(Business $business): array
    {
        return array_values(array_map(
            fn (array $m) => ['code' => (string) $m['code'], 'name' => (string) ($m['name'] ?? $m['code'])],
            $this->payments->getEnabledMethods($business)
        ));
    }

    private function paymentName(Business $business, ?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        foreach ($this->enabledPaymentMethods($business) as $method) {
            if ($method['code'] === $code) {
                return $method['name'];
            }
        }

        return $code;
    }

    private function cartFor(AgentTransaction $transaction, ToolContext $context): Cart
    {
        if ($transaction->cart_id) {
            $cart = Cart::whereKey($transaction->cart_id)->where('business_id', $context->businessId())->lockForUpdate()->first();
            if ($cart && $cart->status === 'active') {
                return $cart;
            }
        }

        $cart = $this->carts->getOrCreateCart($context->businessId(), $context->conversationId());
        $transaction->forceFill(['cart_id' => $cart->id])->save();

        return Cart::whereKey($cart->id)->lockForUpdate()->firstOrFail();
    }
}
