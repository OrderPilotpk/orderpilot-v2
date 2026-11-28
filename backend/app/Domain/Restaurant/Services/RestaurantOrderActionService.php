<?php

namespace App\Domain\Restaurant\Services;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Jobs\CommercialOrderBillingJob;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\KitchenStation;
use App\Models\Message;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderStatusEvent;
use App\Models\User;
use App\Models\WalletReservation;
use App\Services\BusinessPaymentMethodService;
use App\Support\PhoneNormalizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

class RestaurantOrderActionService
{
    /**
     * Human/operator confirmation of an order.
     */
    public function confirm(RestaurantOrder $order, ?User $actor = null): RestaurantOrder
    {
        return DB::transaction(function () use ($order, $actor) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertPermission($actor, $locked->business, 'orders.confirm');

            if ($locked->status === 'confirmed') {
                return $locked->fresh(['customer', 'items', 'statusEvents']);
            }

            if (! in_array($locked->status, ['new', 'pending'], true)) {
                throw new InvalidArgumentException(
                    "INVALID_ORDER_STATUS_TRANSITION: Order cannot be confirmed from status '{$locked->status}'."
                );
            }

            RestaurantOrderStateMachine::assertCanAdvanceStatus($locked, 'confirmed');

            $oldStatus = $locked->status;
            $locked->update(['status' => 'confirmed']);

            $this->recordStatusEvent($locked, $oldStatus, 'confirmed', 'confirm', $actor);

            if ($locked->customer_id) {
                CustomerMetricsService::recalculate($locked->customer_id);
            }

            $this->notifyCustomerOnStatusChange($locked, 'confirmed');

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /**
     * Controlled undo of confirmation (confirmed -> new) before preparation starts.
     */
    public function unconfirm(RestaurantOrder $order, string $reason, ?User $actor = null): RestaurantOrder
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('REASON_REQUIRED: A reason is required to undo order confirmation.');
        }

        return DB::transaction(function () use ($order, $trimmedReason, $actor) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertPermission($actor, $locked->business, 'orders.unconfirm');

            if ($locked->status === 'new') {
                return $locked->fresh(['customer', 'items', 'statusEvents']);
            }

            if ($locked->status !== 'confirmed') {
                throw new InvalidArgumentException(
                    'UNCONFIRM_NOT_ALLOWED: Preparation has already started. This order can no longer be moved back to New.'
                );
            }

            $oldStatus = $locked->status;
            $locked->update(['status' => 'new']);

            $this->recordStatusEvent($locked, $oldStatus, 'new', 'unconfirm', $actor, $trimmedReason);

            if ($locked->customer_id) {
                CustomerMetricsService::recalculate($locked->customer_id);
            }

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /**
     * Kitchen or staff starts preparing the order (confirmed -> preparing).
     */
    public function startPreparing(RestaurantOrder $order, ?User $actor = null, ?KitchenStation $station = null): RestaurantOrder
    {
        return DB::transaction(function () use ($order, $actor, $station) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertPermission($actor, $locked->business, 'orders.start_preparing');

            if ($locked->status === 'preparing') {
                return $locked->fresh(['customer', 'items', 'statusEvents']);
            }

            if (in_array($locked->status, ['new', 'pending'], true)) {
                throw new InvalidArgumentException(
                    'SEQUENTIAL_WORKFLOW_VIOLATION: Order must be confirmed before preparation can start.'
                );
            }

            if ($locked->status !== 'confirmed') {
                throw new InvalidArgumentException(
                    "INVALID_ORDER_STATUS_TRANSITION: Cannot start preparing an order in '{$locked->status}' status."
                );
            }

            RestaurantOrderStateMachine::assertCanAdvanceStatus($locked, 'preparing');

            $oldStatus = $locked->status;
            $locked->update(['status' => 'preparing']);

            $this->recordStatusEvent($locked, $oldStatus, 'preparing', 'start_preparing', $actor, null, null, $station);

            if ($locked->customer_id) {
                CustomerMetricsService::recalculate($locked->customer_id);
            }

            $this->notifyCustomerOnStatusChange($locked, 'preparing');

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /**
     * Mark order ready for pickup, rider, or table service (preparing -> ready).
     */
    public function markReady(RestaurantOrder $order, ?User $actor = null, ?KitchenStation $station = null): RestaurantOrder
    {
        return DB::transaction(function () use ($order, $actor, $station) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertPermission($actor, $locked->business, 'orders.mark_ready');

            if ($locked->status === 'ready') {
                return $locked->fresh(['customer', 'items', 'statusEvents']);
            }

            if ($locked->status !== 'preparing') {
                throw new InvalidArgumentException(
                    'SEQUENTIAL_WORKFLOW_VIOLATION: Order must be in preparing status before it can be marked ready.'
                );
            }

            RestaurantOrderStateMachine::assertCanAdvanceStatus($locked, 'ready');

            $oldStatus = $locked->status;
            $locked->update(['status' => 'ready']);

            $this->recordStatusEvent($locked, $oldStatus, 'ready', 'mark_ready', $actor, null, null, $station);

            if ($locked->customer_id) {
                CustomerMetricsService::recalculate($locked->customer_id);
            }

            $this->notifyCustomerOnStatusChange($locked, 'ready');

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /**
     * Complete an order (ready -> completed).
     * Completed means served: a dine-in cash order may complete while its cash is still pending (paid later per order or at table settlement).
     */
    public function complete(RestaurantOrder $order, ?User $actor = null): RestaurantOrder
    {
        return DB::transaction(function () use ($order, $actor) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertPermission($actor, $locked->business, 'orders.complete');

            if ($locked->status === 'completed') {
                return $locked->fresh(['customer', 'items', 'statusEvents']);
            }

            if ($locked->status !== 'ready') {
                throw new InvalidArgumentException(
                    'SEQUENTIAL_WORKFLOW_VIOLATION: Order must be ready before it can be completed.'
                );
            }

            RestaurantOrderStateMachine::assertCanAdvanceStatus($locked, 'completed');

            $oldStatus = $locked->status;
            $updateData = ['status' => 'completed'];
            if (! $locked->completed_at) {
                $updateData['completed_at'] = now();
            }

            $locked->update($updateData);

            $this->recordStatusEvent($locked, $oldStatus, 'completed', 'complete', $actor);

            // A prepaid order's fee record and its wallet debit are made here, in this same transaction, so completing the order
            // and collecting its commission succeed or fail together. If the commission cannot be settled the order stays 'ready'
            // (nothing changes) and can be completed again. Weekly restaurants and non-wallet orders are billed as before, by the job.
            $this->settleWalletOrder($locked);

            try {
                CommercialOrderBillingJob::dispatch((string) $locked->id)->afterCommit();
            } catch (\Throwable $exception) {
                Log::error('Commercial billing dispatch failed after order completion.', [
                    'order_id' => $locked->id,
                    'business_id' => $locked->business_id,
                    'error' => $exception->getMessage(),
                ]);
            }

            if ($locked->customer_id) {
                CustomerMetricsService::recalculate($locked->customer_id);
            }

            $this->notifyCustomerOnStatusChange($locked, 'completed');

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /** Completes the billing of an order that holds prepaid wallet funds: fee record and wallet debit together, or neither. */
    private function settleWalletOrder(RestaurantOrder $order): void
    {
        if (! app(WalletOrderLifecycle::class)->hasHold($order)) {
            return;
        }

        $safe = 'WALLET_SETTLEMENT_FAILED: The order could not be completed because its commission could not be settled from the prepaid wallet. Nothing was changed; try again or contact OrderPilot support.';
        $lifecycle = app(WalletOrderLifecycle::class);

        try {
            $entry = app(CommercialOrderBillingService::class)->process((string) $order->id);
        } catch (CommercialAccountingException $exception) {
            Log::error('Prepaid order commission could not be settled; completion was not applied.', [
                'order_id' => $order->id, 'business_id' => $order->business_id, 'error' => $exception->getMessage(),
            ]);

            throw new InvalidArgumentException($safe);
        }

        // Billing can also answer without failing: "pending review" (for example the order's totals do not add up) or "excluded". An
        // order that holds funds may only complete when its fee record is charged AND its hold is settled with a real debit. Anything
        // else undoes this whole completion (the order stays ready, the hold stays intact) so it can be corrected and retried.
        if ($entry?->billing_status !== OrderBillingEntry::STATUS_CHARGED
            || $lifecycle->holdStatus($order) !== WalletReservation::STATUS_SETTLED
            || ! $lifecycle->hasDebit($order)) {
            Log::error('Prepaid order commission was not settled; completion was not applied.', [
                'order_id' => $order->id, 'business_id' => $order->business_id,
                'billing_status' => $entry?->billing_status, 'reason' => $entry?->exclusion_reason, 'hold' => $lifecycle->holdStatus($order),
            ]);

            throw new InvalidArgumentException($safe);
        }
    }

    private function releaseWalletHold(RestaurantOrder $order): void
    {
        $lifecycle = app(WalletOrderLifecycle::class);
        if ($lifecycle->activeHold($order) !== null) {
            $lifecycle->releaseForOrder($order);
        }
    }

    /**
     * Terminal cancellation of an active order.
     */
    public function cancel(RestaurantOrder $order, string $reason, ?User $actor = null): RestaurantOrder
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('REASON_REQUIRED: A cancellation reason is required.');
        }

        return DB::transaction(function () use ($order, $trimmedReason, $actor) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'cancelled') {
                return $locked->fresh(['customer', 'items', 'statusEvents']);
            }

            if ($locked->status === 'completed') {
                throw new InvalidArgumentException('TERMINAL_STATE_LOCKED: Completed orders cannot be cancelled.');
            }

            $isPaid = $locked->payment_status === 'paid';
            $permission = $isPaid ? 'orders.cancel_paid' : 'orders.cancel_unpaid';
            $this->assertPermission($actor, $locked->business, $permission);

            $oldStatus = $locked->status;
            $locked->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $actor?->id,
                'cancellation_reason' => $trimmedReason,
            ]);

            $this->recordStatusEvent($locked, $oldStatus, 'cancelled', 'cancel', $actor, $trimmedReason);

            // The commission held for this order is given back, once, in the same transaction. No commission for an unfinished order.
            $this->releaseWalletHold($locked);

            if ($locked->customer_id) {
                CustomerMetricsService::recalculate($locked->customer_id);
            }

            $this->notifyCustomerOnStatusChange($locked, 'cancelled');

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /**
     * Settle cash for a dine-in order.
     */
    public function settleCash(RestaurantOrder $order, ?User $actor = null): RestaurantOrder
    {
        return DB::transaction(function () use ($order, $actor) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertPermission($actor, $locked->business, 'orders.settle_cash');

            RestaurantOrderStateMachine::assertCashSettlementAllowed($locked);

            if ($locked->payment_status === 'paid') {
                return $locked->fresh(['customer', 'items', 'statusEvents']);
            }

            $locked->update([
                'payment_status' => 'paid',
                'payment_verified_at' => now(),
                'payment_verified_by' => $actor?->id,
                'payment_rejected_at' => null,
                'payment_rejection_reason' => null,
            ]);

            $this->recordStatusEvent($locked, $locked->status, $locked->status, 'settle_cash', $actor, null, [
                'payment_status' => 'paid',
                'settlement_type' => 'cash',
            ]);

            if ($locked->customer_id) {
                CustomerMetricsService::recalculate($locked->customer_id);
            }

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /**
     * Verify online payment proof for an order.
     */
    public function verifyPayment(RestaurantOrder $order, ?User $actor = null): RestaurantOrder
    {
        return DB::transaction(function () use ($order, $actor) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertPermission($actor, $locked->business, 'orders.verify_payment');

            if ($locked->payment_status === 'paid') {
                throw new InvalidArgumentException(
                    'PAYMENT_ALREADY_VERIFIED: This order payment has already been verified and marked as paid.'
                );
            }

            RestaurantOrderStateMachine::assertPaymentVerificationAllowed($locked);

            $isManualOnline = BusinessPaymentMethodService::requiresReceipt($locked->payment_method);
            if ($isManualOnline) {
                if ($locked->payment_status !== 'verification_pending' || empty($locked->payment_receipt_path)) {
                    throw new InvalidArgumentException(
                        'RECEIPT_REQUIRED: Payment receipt must be uploaded and in verification_pending status before payment can be verified.'
                    );
                }
            } else {
                if (! in_array($locked->payment_status, ['verification_pending', 'pending'], true)) {
                    throw new InvalidArgumentException(
                        "INVALID_PAYMENT_STATUS: Order payment cannot be verified from status '{$locked->payment_status}'."
                    );
                }
            }

            $updateData = [
                'payment_status' => 'paid',
                'payment_verified_at' => now(),
                'payment_verified_by' => $actor?->id,
                'payment_rejected_at' => null,
                'payment_rejection_reason' => null,
            ];

            $nextStatus = RestaurantOrderStateMachine::statusAfterPaymentVerification((string) $locked->status);
            $statusChanged = false;
            $oldStatus = $locked->status;
            if ($nextStatus !== null) {
                $updateData['status'] = $nextStatus;
                $statusChanged = true;
            }

            $locked->update($updateData);

            $this->recordStatusEvent($locked, $oldStatus, $locked->status, 'verify_payment', $actor, null, [
                'payment_status' => 'paid',
                'auto_confirmed' => $statusChanged,
            ]);

            if ($locked->customer_id) {
                CustomerMetricsService::recalculate($locked->customer_id);
            }

            $formattedTotal = number_format($locked->total);
            $notificationText = "Payment verify ho gayi ✅\nOrder {$locked->order_number} confirm ho gaya hai.\nPaid: {$formattedTotal} PKR.";
            $this->sendTransactionalWhatsAppNotification($locked, $notificationText, 'payment_verified');

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /**
     * Reject online payment proof for an order.
     */
    public function rejectPayment(RestaurantOrder $order, string $reason, ?User $actor = null): RestaurantOrder
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('REASON_REQUIRED: A rejection reason is required.');
        }

        return DB::transaction(function () use ($order, $trimmedReason, $actor) {
            $locked = RestaurantOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertPermission($actor, $locked->business, 'orders.reject_payment');

            RestaurantOrderStateMachine::assertPaymentRejectionAllowed($locked);

            $locked->update([
                'payment_status' => 'rejected',
                'payment_rejected_at' => now(),
                'payment_rejection_reason' => $trimmedReason,
            ]);

            $this->recordStatusEvent($locked, $locked->status, $locked->status, 'reject_payment', $actor, $trimmedReason, [
                'payment_status' => 'rejected',
            ]);

            $notificationText = "Payment verify nahi ho saki.\nReason: {$trimmedReason}\nPlease correct payment/receipt bhej dein.";
            $this->sendTransactionalWhatsAppNotification($locked, $notificationText, 'payment_rejected');

            return $locked->fresh(['customer', 'items', 'statusEvents']);
        });
    }

    /**
     * Record an audit event for an order status transition.
     */
    public function recordStatusEvent(
        RestaurantOrder $order,
        ?string $fromStatus,
        string $toStatus,
        string $action,
        ?User $actor = null,
        ?string $reason = null,
        ?array $metadata = null,
        ?KitchenStation $station = null
    ): RestaurantOrderStatusEvent {
        return RestaurantOrderStatusEvent::create([
            'business_id' => $order->business_id,
            'order_id' => $order->id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'action' => $action,
            'actor_id' => $actor?->id,
            'actor_type' => $station ? 'kitchen_station' : ($actor ? 'user' : 'system'),
            'reason' => $reason,
            'metadata' => $station ? array_merge($metadata ?? [], [
                'station_id' => $station->id,
                'station_name' => $station->name,
            ]) : $metadata,
            'created_at' => now(),
        ]);
    }

    /**
     * Assert that the actor has the required permission for the business.
     */
    private function assertPermission(?User $actor, Business $business, string $permission): void
    {
        if (! $actor) {
            return;
        }

        if (! RestaurantRbacService::can($actor, $business, $permission)) {
            throw new AuthorizationException('FORBIDDEN: You do not have permission to perform this action.');
        }
    }

    /**
     * Send WhatsApp notification to customer and record in message history on order state change.
     */
    public function notifyCustomerOnStatusChange(RestaurantOrder $order, string $newStatus): void
    {
        try {
            $formattedTotal = number_format($order->total);
            $fulfillment = $order->fulfillment_type ?: 'delivery';

            $statusMessages = match ($fulfillment) {
                'pickup' => [
                    'confirmed' => "🎉 Order Confirmed! Aap ka takeaway order #{$order->order_number} (PKR {$formattedTotal}) confirm ho chuka hai.",
                    'preparing' => "👨‍🍳 Order Update: Aap ka takeaway order #{$order->order_number} prepare ho raha hai!",
                    'ready' => "🛍️ Order Ready! Aap ka order #{$order->order_number} pickup ke liye tayyar hai. Counter se collect kar sakte hain!",
                    'completed' => "✅ Order Collected! Aap ka order #{$order->order_number} collect ho chuka hai. Thank you for ordering! ✨",
                    'cancelled' => "⚠️ Order Update: Aap ka order #{$order->order_number} cancel kar diya gaya hai. Agar koi sawal ho toh humein message karein.",
                ],
                'dine_in' => [
                    'confirmed' => "🎉 Order Confirmed! Table {$order->table_number} ka order #{$order->order_number} confirm ho chuka hai.",
                    'preparing' => "👨‍🍳 Kitchen Update: Table {$order->table_number} ka order prepare ho raha hai.",
                    'ready' => "🍽️ Order Ready! Table {$order->table_number} ka order service ke liye tayyar hai.",
                    'completed' => "✅ Order Served! Table {$order->table_number} ka order complete ho gaya hai. Enjoy your meal! ✨",
                    'cancelled' => "⚠️ Order Update: Table {$order->table_number} ka order #{$order->order_number} cancel kar diya gaya hai.",
                ],
                default => [
                    'confirmed' => "🎉 Order Confirmed! Aap ka order #{$order->order_number} (PKR {$formattedTotal}) confirm ho chuka hai. Kitchen mein tayyari shuru ho rahi hai!",
                    'preparing' => "👨‍🍳 Order Update: Aap ka order #{$order->order_number} kitchen mein prepare hona shuru ho gaya hai!",
                    'ready' => "🛵 Order Ready! Aap ka order #{$order->order_number} tayyar hai aur dispatch ke liye wait kar raha hai.",
                    'completed' => "✅ Order Delivered! Aap ka order #{$order->order_number} (PKR {$formattedTotal}) successfully deliver ho gaya hai. Taste kaisa laga, zaroor batayiye ga! Thank you for ordering! ✨",
                    'cancelled' => "⚠️ Order Update: Aap ka order #{$order->order_number} cancel kar diya gaya hai. Agar koi sawal ho toh humein message karein.",
                ],
            };

            if (! isset($statusMessages[$newStatus])) {
                return;
            }

            $notificationText = $statusMessages[$newStatus];

            $conversation = $order->conversation
                ?: Conversation::where('business_id', $order->business_id)
                    ->where('customer_id', $order->customer_id)
                    ->latest('updated_at')
                    ->first();

            if ($conversation) {
                $message = Message::create([
                    'business_id' => $order->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => 'msg_'.(string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'operator',
                    'content' => $notificationText,
                    'message_type' => 'text',
                    'status' => $conversation->isTest() ? 'sent' : 'queued',
                    'metadata' => [
                        'sender_name' => 'Order Notification',
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'status' => $newStatus,
                        'fulfillment_type' => $fulfillment,
                    ],
                ]);

                $conversation->update([
                    'last_message_preview' => $notificationText,
                    'last_message_at' => now(),
                ]);

                event(new MessageCreated($message));
                event(new ConversationUpdated($conversation));

                $targetJid = $conversation->canonical_reply_jid
                    ?: $conversation->remote_jid
                    ?: ($order->customer?->whatsapp_jid)
                    ?: ($order->customer?->phone ? (PhoneNormalizer::toDigits($order->customer->phone).'@s.whatsapp.net') : null);

                if ($targetJid && ! $conversation->isTest()) {
                    SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                        'client_message_id' => $message->client_message_id,
                        'to_jid' => (string) $targetJid,
                    ])->afterCommit();
                }
            } elseif ($order->customer?->phone && ! str_starts_with($order->customer->phone, 'TEST-')) {
                $cleanPhone = PhoneNormalizer::toDigits($order->customer->phone);
                if ($cleanPhone) {
                    $targetJid = $cleanPhone.'@s.whatsapp.net';
                    SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                        'to_jid' => (string) $targetJid,
                    ])->afterCommit();
                }
            }
        } catch (\Throwable $e) {
            Log::error("[OrderStatusNotification] Failed to dispatch status notification for order {$order->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);
        }
    }

    /**
     * Send transactional WhatsApp notification to customer safely without failing the payment action.
     */
    public function sendTransactionalWhatsAppNotification(RestaurantOrder $order, string $notificationText, string $actionType): void
    {
        try {
            $conversation = $order->conversation
                ?: Conversation::where('business_id', $order->business_id)
                    ->where('customer_id', $order->customer_id)
                    ->latest('updated_at')
                    ->first();

            if ($conversation) {
                $message = Message::create([
                    'business_id' => $order->business_id,
                    'conversation_id' => $conversation->id,
                    'client_message_id' => 'msg_'.(string) Str::uuid(),
                    'direction' => 'outbound',
                    'sender_type' => 'operator',
                    'content' => $notificationText,
                    'message_type' => 'text',
                    'status' => $conversation->isTest() ? 'sent' : 'queued',
                    'metadata' => [
                        'sender_name' => 'Payment Notification',
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'action' => $actionType,
                        'payment_status' => $order->payment_status,
                    ],
                ]);

                $conversation->update([
                    'last_message_preview' => $notificationText,
                    'last_message_at' => now(),
                ]);

                event(new MessageCreated($message));
                event(new ConversationUpdated($conversation));

                if (! $conversation->isTest()) {
                    $targetJid = $conversation->canonical_reply_jid
                        ?: $conversation->remote_jid
                        ?: ($order->customer?->whatsapp_jid)
                        ?: ($order->customer?->phone ? (PhoneNormalizer::toDigits($order->customer->phone).'@s.whatsapp.net') : null);

                    if ($targetJid) {
                        SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                            'client_message_id' => $message->client_message_id,
                            'to_jid' => (string) $targetJid,
                        ])->afterCommit();
                    }
                }
            } elseif ($order->customer?->phone && ! str_starts_with($order->customer->phone, 'TEST-')) {
                $cleanPhone = PhoneNormalizer::toDigits($order->customer->phone);
                if ($cleanPhone) {
                    $targetJid = $cleanPhone.'@s.whatsapp.net';
                    SendWhatsAppMessage::dispatch($order->business_id, (string) $targetJid, $notificationText, [
                        'to_jid' => (string) $targetJid,
                    ])->afterCommit();
                }
            }
        } catch (\Throwable $e) {
            Log::error("[PaymentNotification] Failed to dispatch payment notification for order {$order->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);
        }
    }
}
