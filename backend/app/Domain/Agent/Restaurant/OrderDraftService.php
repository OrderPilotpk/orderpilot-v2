<?php

namespace App\Domain\Agent\Restaurant;

use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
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
    public function resetSession(Conversation $conversation, ?\Carbon\CarbonInterface $at = null): void
    {
        DB::transaction(function () use ($conversation, $at) {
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

            app(ConversationSessionManager::class)->performSessionRollover($locked, $at !== null ? \Illuminate\Support\Carbon::instance($at) : now());
            $conversation->metadata = $locked->metadata;
        });
    }

    /**
     * Closes the unfinished draft (and its summaries and cart) when nothing touched it since $olderThan, so a
     * late "yes" can never confirm a cart the customer left hours ago. A draft changed after that moment, such as
     * one created by the very message being processed (a retried job), is left alone.
     */
    public function expireIdleDraft(Conversation $conversation, \Carbon\CarbonInterface $olderThan): bool
    {
        return (bool) DB::transaction(function () use ($conversation, $olderThan) {
            $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $transaction = $this->live((string) $locked->id, true);
            if ($transaction === null || $transaction->updated_at->greaterThan($olderThan)) {
                return false;
            }

            $this->supersedeConfirmations($transaction);
            $transaction->forceFill([
                'state' => AgentTransaction::STATE_CANCELLED,
                'active_key' => null,
                'version' => $transaction->version + 1,
            ])->save();
            if ($transaction->cart_id !== null) {
                foreach (\App\Models\Cart::whereKey($transaction->cart_id)->where('status', 'active')->get() as $cart) {
                    $cart->update(['status' => 'abandoned', 'version' => $cart->version + 1]);
                }
            }
            AgentConfirmationRequest::where('conversation_id', $locked->id)
                ->where('active_key', AgentTransaction::ACTIVE)
                ->update(['status' => AgentConfirmationRequest::STATUS_SUPERSEDED, 'active_key' => null, 'updated_at' => now()]);

            return true;
        });
    }

    public function supersedeConfirmations(AgentTransaction $transaction, string $status = AgentConfirmationRequest::STATUS_SUPERSEDED): void
    {
        AgentConfirmationRequest::where('transaction_id', $transaction->id)
            ->where('active_key', AgentTransaction::ACTIVE)
            ->update(['status' => $status, 'active_key' => null, 'updated_at' => now()]);
    }

    /**
     * Every selection on the draft must still be orderable exactly as chosen, by the
     * rules add_to_order applies when a line is added: the item or deal exists at this
     * business and is available; a chosen variant still exists for that item and is
     * available; every chosen add-on still exists for that item at this business and
     * is available. Nothing is removed or substituted here: the problems are returned
     * so the customer can correct the order. Deleting a variant or deal clears the cart
     * line's reference (nullOnDelete), so a stored choice without one was deleted.
     *
     * @return array<int, array{line_id: string, item: string, code: string, message: string}>
     */
    public function selectionProblems(AgentTransaction $transaction, Business $business): array
    {
        $cart = $transaction->cart_id ? Cart::find($transaction->cart_id) : null;
        if ($cart === null || $cart->status !== 'active') {
            return [];
        }

        $problems = [];
        $add = function (CartItem $line, string $code, string $message) use (&$problems) {
            $problems[] = ['line_id' => (string) $line->id, 'item' => (string) $line->item_name_snapshot, 'code' => $code, 'message' => $message];
        };
        $ofBusiness = fn ($model) => $model !== null && (string) $model->business_id === (string) $business->id;

        foreach (CartItem::where('cart_id', $cart->id)->with(['menuItem.addOns', 'variant', 'deal'])->orderBy('created_at')->get() as $line) {
            $name = (string) $line->item_name_snapshot;

            if ($line->menu_deal_id || ($line->menu_item_id === null && ! empty($line->deal_snapshot))) {
                if (! $ofBusiness($line->deal) || ! $line->deal->is_available) {
                    $add($line, 'DEAL_UNAVAILABLE', "{$name} is no longer available.");
                }

                continue;
            }

            $item = $line->menuItem;
            if (! $ofBusiness($item) || ! $item->is_available) {
                $add($line, 'ITEM_UNAVAILABLE', "{$name} is no longer available.");

                continue;
            }

            $variantName = trim((string) $line->variant_name_snapshot);
            if ($line->variant_id === null && $variantName !== '') {
                $add($line, 'VARIANT_UNAVAILABLE', "The {$variantName} option of {$name} is no longer on the menu.");
            } elseif ($line->variant_id !== null && ($line->variant === null || (string) $line->variant->item_id !== (string) $item->id
                || ! $ofBusiness($line->variant) || $line->variant->is_available === false)) {
                $add($line, 'VARIANT_UNAVAILABLE', "The {$variantName} option of {$name} is no longer available.");
            }

            foreach ((array) ($line->add_ons_snapshot ?? []) as $selected) {
                $addOn = $item->addOns->first(fn ($a) => (string) $a->id === (string) ($selected['id'] ?? ''));
                if (! $ofBusiness($addOn) || ! $addOn->is_available) {
                    $add($line, 'ADD_ON_UNAVAILABLE', 'The add-on '.($selected['name'] ?? '')." on {$name} is no longer available.");
                }
            }
        }

        return $problems;
    }

    /**
     * Brings every draft line to the current catalog price of its item, variant,
     * add-ons or deal, with the same arithmetic as RestaurantCartService (unit price
     * times quantity plus each add-on price times its quantity; a deal is its price
     * times quantity). A line whose item, variant or deal no longer exists is left to
     * the commit-time availability checks. Returns whether any price changed; the
     * caller decides what that means for an outstanding summary.
     */
    public function repriceFromCatalog(AgentTransaction $transaction): bool
    {
        $cart = $transaction->cart_id ? Cart::whereKey($transaction->cart_id)->lockForUpdate()->first() : null;
        if ($cart === null || $cart->status !== 'active') {
            return false;
        }

        $changed = false;
        foreach (CartItem::where('cart_id', $cart->id)->with(['menuItem.addOns', 'variant', 'deal'])->get() as $line) {
            $quantity = (int) $line->quantity;
            $addOns = (array) ($line->add_ons_snapshot ?? []);

            if ($line->menu_deal_id) {
                if ($line->deal === null) {
                    continue;
                }
                $unit = round((float) $line->deal->price, 2);
                $updates = ['deal_snapshot' => array_merge((array) ($line->deal_snapshot ?? []), ['deal_price' => $unit])];
            } else {
                if ($line->menuItem === null || ($line->variant_id && $line->variant === null)) {
                    continue;
                }
                $base = (float) $line->menuItem->price;
                $unit = $line->variant !== null && $line->variant->price_override !== null ? (float) $line->variant->price_override : $base;
                $addOns = array_map(function (array $addOn) use ($line) {
                    $current = $line->menuItem->addOns->first(fn ($a) => (string) $a->id === (string) ($addOn['id'] ?? ''));

                    return $current !== null ? array_merge($addOn, ['price' => (float) $current->price]) : $addOn;
                }, $addOns);
                $updates = ['variant_price_adjustment' => $line->variant !== null ? round($unit - $base, 2) : 0.0, 'add_ons_snapshot' => $addOns];
            }

            $addOnsSum = array_sum(array_map(fn ($a) => (float) ($a['price'] ?? 0) * (int) ($a['quantity'] ?? 1), $addOns));
            $lineTotal = round($unit * $quantity + $addOnsSum, 2);
            $addOnPricesChanged = array_map(fn ($a) => round((float) ($a['price'] ?? 0), 2), $addOns)
                !== array_map(fn ($a) => round((float) ($a['price'] ?? 0), 2), (array) ($line->add_ons_snapshot ?? []));

            if (round((float) $line->unit_price, 2) !== round($unit, 2) || round((float) $line->line_total, 2) !== $lineTotal || $addOnPricesChanged) {
                $line->update(['unit_price' => $unit, 'line_total' => $lineTotal] + $updates);
                $changed = true;
            }
        }

        if ($changed) {
            $this->carts->recalculateTotals($cart);
        }

        return $changed;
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
