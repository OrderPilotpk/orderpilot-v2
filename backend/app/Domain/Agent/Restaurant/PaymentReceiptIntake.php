<?php

namespace App\Domain\Agent\Restaurant;

use App\Domain\Agent\CustomerNotices;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\InboundMediaStorage;
use App\Services\PaymentReceiptStorageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Payment receipts sent to a kernel-owned conversation. Deterministic: the image
 * or document (identified by trusted transport metadata, never by its content)
 * is attached to the customer's single eligible order, or the customer is asked
 * which order it is for. A receipt only moves an order to verification_pending
 * once it is durably stored and associated; verifying a payment stays with the
 * owner or manager. Eligibility is the canonical order lifecycle: the customer's
 * own order, a manual payment method, a payment state that accepts a receipt and
 * an active order status. There is no configured payment deadline, so an order's
 * age alone never makes it ineligible. While the customer still has an order in
 * progress (not yet placed), a receipt is never reported as attached and is never
 * attached to an older order without the customer naming it. Every reply states the
 * real outcome once, in the customer's language.
 */
class PaymentReceiptIntake
{
    /** Payment methods that need a receipt (as in the existing bot). */
    private const MANUAL_METHODS = ['jazzcash', 'easypaisa', 'bank_transfer', 'online', 'bank'];

    /** Payment states that accept a (re)submitted receipt. */
    private const AWAITING = ['awaiting_receipt', 'rejected', 'pending'];

    public const PENDING_KEY = 'agent_pending_receipt';

    private const PENDING_TTL_MINUTES = 60;

    public function __construct(
        private readonly InboundMediaStorage $media,
        private readonly PaymentReceiptStorageService $receipts,
        private readonly OrderDraftService $drafts,
    ) {}

    /** An inbound customer image or document, never a voice note. */
    public function isReceiptCandidate(Message $message): bool
    {
        $metadata = $message->metadata ?? [];
        $isAudio = in_array($message->message_type, ['audio', 'voice'], true)
            || ($metadata['media_type'] ?? null) === 'audio'
            || ! empty($metadata['audio_base64'])
            || ! empty($metadata['voice_file_path']);

        return $message->direction === 'inbound'
            && ! $isAudio
            && in_array($message->message_type, ['image', 'document'], true)
            && ! empty($metadata['media_path']);
    }

    /**
     * @return array{outcome: string, reply: string, order_number?: string}
     */
    public function receive(Conversation $conversation, Message $message, string $language = CustomerLanguageResolver::LANG_ENGLISH): array
    {
        $eligible = $this->eligible($conversation)->get();
        $orderInProgress = $this->hasOrderInProgress($conversation);

        // Several candidates, or an unplaced order plus an older one awaiting payment: the customer names the order.
        if ($eligible->count() > 1 || ($orderInProgress && $eligible->isNotEmpty())) {
            $conversation->forceFill(['metadata' => array_merge($conversation->metadata ?? [], [self::PENDING_KEY => [
                'message_id' => (string) $message->id,
                'order_ids' => $eligible->pluck('id')->map(fn ($id) => (string) $id)->all(),
                'order_numbers' => $eligible->pluck('order_number')->all(),
                'expires_at' => now()->addMinutes(self::PENDING_TTL_MINUTES)->toIso8601String(),
            ]])])->save();
            $numbers = $eligible->pluck('order_number')->implode(', ');

            return ['outcome' => 'selection_required', 'reply' => CustomerNotices::text($orderInProgress ? 'receipt_choose_order_draft' : 'receipt_choose_order', $language, ['orders' => $numbers])];
        }

        // The order the customer is paying for has not been placed: nothing to attach to yet.
        if ($orderInProgress) {
            return ['outcome' => 'order_not_placed', 'reply' => CustomerNotices::text('receipt_order_not_placed', $language)];
        }

        if ($eligible->count() === 1) {
            return $this->attach($conversation, $message, $eligible->first(), $language);
        }

        $verifying = $this->customerOrders($conversation)->where('payment_status', 'verification_pending')->latest()->first();
        if ($verifying !== null) {
            return ['outcome' => 'already_submitted', 'reply' => CustomerNotices::text('receipt_already_submitted', $language, ['order' => (string) $verifying->order_number])];
        }

        // Nothing is waiting for a receipt (none placed, not a manual payment, no longer active, or already paid).
        $conversation->update(['ai_status' => 'needs_attention']);

        return ['outcome' => 'no_eligible_order', 'reply' => CustomerNotices::text('receipt_no_order', $language)];
    }

    /**
     * After a selection question: a text message naming exactly one of the candidate
     * order numbers attaches the earlier receipt. Anything else leaves it pending.
     *
     * @return array{outcome: string, reply: string, order_number?: string}|null
     */
    public function resolveSelection(Conversation $conversation, Message $message, string $language = CustomerLanguageResolver::LANG_ENGLISH): ?array
    {
        $pending = ($conversation->metadata ?? [])[self::PENDING_KEY] ?? null;
        if (! is_array($pending) || $message->direction !== 'inbound' || now()->greaterThan($pending['expires_at'] ?? now()->subMinute())) {
            return null;
        }

        $text = mb_strtoupper((string) $message->content);
        $named = array_values(array_filter((array) ($pending['order_numbers'] ?? []), fn ($number) => preg_match('/(?<![A-Z0-9])'.preg_quote(mb_strtoupper((string) $number), '/').'(?![A-Z0-9])/u', $text) === 1));
        if (count($named) !== 1) {
            return null;
        }

        $receipt = Message::where('conversation_id', $conversation->id)->find($pending['message_id'] ?? null);
        $order = $this->eligible($conversation)->whereIn('id', (array) ($pending['order_ids'] ?? []))->where('order_number', $named[0])->first();
        $this->clearPending($conversation);
        if ($receipt === null || $order === null) {
            return ['outcome' => 'selection_no_longer_eligible', 'reply' => CustomerNotices::text('receipt_order_no_longer_waiting', $language, ['order' => (string) $named[0]])];
        }

        return $this->attach($conversation, $receipt, $order, $language);
    }

    public function clearPending(Conversation $conversation): void
    {
        $metadata = $conversation->metadata ?? [];
        if (array_key_exists(self::PENDING_KEY, $metadata)) {
            unset($metadata[self::PENDING_KEY]);
            $conversation->forceFill(['metadata' => $metadata])->save();
        }
    }

    /** @return array{outcome: string, reply: string, order_number?: string} */
    private function attach(Conversation $conversation, Message $receipt, RestaurantOrder $order, string $language): array
    {
        $bytes = $this->media->read($receipt->metadata['media_path'] ?? null);
        if ($bytes === null) {
            return ['outcome' => 'unreadable', 'reply' => CustomerNotices::text('receipt_unreadable', $language)];
        }

        try {
            // Durable storage first; the order changes only once the file is safely stored.
            $stored = $this->receipts->storeBytes($bytes, (string) $conversation->business_id, (string) $receipt->id);
        } catch (InvalidArgumentException) {
            return ['outcome' => 'invalid_file', 'reply' => CustomerNotices::text('receipt_invalid_file', $language)];
        } catch (Throwable $e) {
            Log::error('Agent receipt storage failed', ['order_id' => (string) $order->id, 'error' => class_basename($e)]);

            return ['outcome' => 'storage_failed', 'reply' => CustomerNotices::text('receipt_storage_failed', $language)];
        }

        $outcome = DB::transaction(function () use ($conversation, $order, $stored) {
            $locked = $this->customerOrders($conversation)->whereKey($order->id)->lockForUpdate()->first();
            if ($locked === null) {
                return 'not_found';
            }
            // The same receipt message delivered or processed again changes nothing.
            if ($locked->payment_status === 'verification_pending' && $locked->payment_receipt_path === $stored['path']) {
                return 'already_attached';
            }
            if (! in_array($locked->payment_status, self::AWAITING, true) || ! RestaurantOrderStateMachine::isActive((string) $locked->status)) {
                return 'no_longer_eligible';
            }
            $locked->update([
                'payment_receipt_path' => $stored['path'],
                'payment_status' => 'verification_pending',
                'payment_rejection_reason' => null,
                'payment_rejected_at' => null,
            ]);

            return 'attached';
        });

        if (in_array($outcome, ['attached', 'already_attached'], true)) {
            $conversation->update(['ai_status' => 'awaiting_payment_verification']);

            return ['outcome' => $outcome, 'order_number' => $order->order_number, 'reply' => CustomerNotices::text('receipt_attached', $language, ['order' => (string) $order->order_number])];
        }

        return ['outcome' => $outcome, 'reply' => CustomerNotices::text('receipt_order_no_longer_waiting', $language, ['order' => (string) $order->order_number])];
    }

    /** The customer is still putting an order together: a live draft with at least one item. */
    private function hasOrderInProgress(Conversation $conversation): bool
    {
        $transaction = $this->drafts->live((string) $conversation->id);

        return $transaction !== null && $transaction->cart_id !== null
            && Cart::whereKey($transaction->cart_id)->where('status', 'active')->whereHas('items')->exists();
    }

    /** Orders of this conversation's customer at this business only. */
    private function customerOrders(Conversation $conversation): Builder
    {
        return RestaurantOrder::where('business_id', $conversation->business_id)
            ->where(fn ($q) => $conversation->customer_id
                ? $q->where('customer_id', $conversation->customer_id)
                : $q->where('conversation_id', $conversation->id));
    }

    private function eligible(Conversation $conversation): Builder
    {
        return $this->customerOrders($conversation)
            ->whereIn('payment_method', self::MANUAL_METHODS)
            ->whereIn('payment_status', self::AWAITING)
            ->whereIn('status', RestaurantOrderStateMachine::activeStatuses())
            ->latest();
    }

    /** @return Collection<int, RestaurantOrder> */
    public function eligibleOrders(Conversation $conversation): Collection
    {
        return $this->eligible($conversation)->get();
    }
}
