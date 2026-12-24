<?php

namespace App\Domain\Agent\Restaurant;

use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\CommercialBilling\Entitlements\FeatureRefusal;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Consent protocol for restaurant orders.
 *
 * 1. request():  the backend prices the draft and records a confirmation request
 *                bound to the transaction version and a content fingerprint.
 * 2. issue():    the host delivers the server-rendered summary to the customer and
 *                records which message carried it.
 * 3. confirm():  the order is created only if the request is live, delivered,
 *                unexpired and unconsumed, the draft still matches the fingerprint,
 *                the confirming message arrived after the summary, and an
 *                independent classifier reads that message as consent. The
 *                consuming message is unique, and the order idempotency key is
 *                derived from the request, so retries and replays cannot create a
 *                second order. The committed order is then compared line for line
 *                with the confirmed snapshot; any difference rolls everything back.
 *
 * Prices are always the current catalog's: the draft is re-priced before a summary
 * is recorded and again before a confirmation is consumed. If a price changed after
 * the customer saw the summary, nothing is placed, that summary is withdrawn and a
 * new summary at the current prices needs fresh consent. Likewise, every selected
 * item, deal, variant and add-on must still be available at both steps; nothing is
 * dropped or substituted, the customer corrects the order and confirms it again.
 *
 * While the restaurant cannot take orders (closed, and not accepting orders when
 * closed) no summary is issued, and an outstanding one is withdrawn rather than left
 * open to be confirmed again; the draft is kept for when it opens.
 */
class CheckoutService
{
    public function __construct(
        private readonly OrderDraftService $drafts,
        private readonly CheckoutSummaryRenderer $renderer,
        private readonly ConsentClassifier $classifier,
        private readonly RestaurantOrderService $orders,
        private readonly BusinessPaymentMethodService $payments,
        private readonly CommittedOrderVerifier $verifier,
        private readonly BusinessOperatingHoursService $hours,
    ) {}

    /** @throws DraftChangeRejected */
    public function request(ToolContext $context): AgentConfirmationRequest
    {
        $request = DB::transaction(function () use ($context) {
            $this->lockConversation($context->conversationId());
            $transaction = $this->drafts->live($context->conversationId(), true);
            if ($transaction === null) {
                throw new DraftChangeRejected('ORDER_EMPTY', 'There is no order yet. Add items first.');
            }

            // A summary that cannot be confirmed now would only invite a confirmation that must fail.
            if (! $this->orders->acceptsOrdersNow($context->business)) {
                $this->reopen($transaction);

                return $this->closedRejection($context);
            }

            $this->assertSelectionsAvailable($transaction, $context);
            $this->drafts->repriceFromCatalog($transaction);
            $snapshot = $this->drafts->snapshot($transaction, $context->business);
            $missing = $this->drafts->missing($snapshot);
            if ($missing !== []) {
                throw new DraftChangeRejected('CHECKOUT_INCOMPLETE', 'The order is missing: '.implode(', ', $missing).'.', ['missing' => $missing]);
            }

            $this->drafts->supersedeConfirmations($transaction);
            $request = AgentConfirmationRequest::create([
                'business_id' => $context->businessId(),
                'conversation_id' => $context->conversationId(),
                'transaction_id' => $transaction->id,
                'transaction_version' => $transaction->version,
                'fingerprint' => $this->drafts->fingerprint($snapshot),
                'summary' => $snapshot,
                'summary_text' => $this->renderer->render($snapshot),
                'requested_by_message_id' => $context->inboundMessageId,
                'expires_at' => now()->addMinutes((int) Config::get('agent.ordering.confirmation_ttl_minutes', 15)),
                'status' => AgentConfirmationRequest::STATUS_PENDING_ISSUE,
                'active_key' => AgentTransaction::ACTIVE,
            ]);
            $transaction->forceFill(['state' => AgentTransaction::STATE_AWAITING_CONFIRMATION])->save();

            return $request;
        });

        if ($request instanceof DraftChangeRejected) {
            throw $request;
        }

        return $request;
    }

    /** Records delivery of the summary. Only the current, not-yet-issued request can be issued. */
    public function issue(string $requestId, Message $summaryMessage): bool
    {
        return DB::transaction(function () use ($requestId, $summaryMessage) {
            $this->lockConversation((string) $summaryMessage->conversation_id);
            $request = AgentConfirmationRequest::whereKey($requestId)->lockForUpdate()->first();
            if (! $request || $request->status !== AgentConfirmationRequest::STATUS_PENDING_ISSUE || $request->active_key !== AgentTransaction::ACTIVE
                || (string) $request->conversation_id !== (string) $summaryMessage->conversation_id) {
                return false;
            }

            $request->forceFill([
                'status' => AgentConfirmationRequest::STATUS_ISSUED,
                'issued_message_id' => $summaryMessage->id,
                'issued_at' => $summaryMessage->created_at,
                'preexisting_inbound_ids' => Message::where('conversation_id', $request->conversation_id)
                    ->where('direction', 'inbound')
                    ->where('created_at', '>=', $summaryMessage->created_at)
                    ->pluck('id')->map(fn ($id) => (string) $id)->all(),
            ])->save();

            return true;
        });
    }

    /** @throws DraftChangeRejected */
    public function cancel(ToolContext $context, string $requestId): AgentConfirmationRequest
    {
        return DB::transaction(function () use ($context, $requestId) {
            $this->lockConversation($context->conversationId());
            $request = $this->ownedRequest($context, $requestId, true);
            if ($request->active_key !== AgentTransaction::ACTIVE) {
                throw new DraftChangeRejected('CONFIRMATION_NOT_ACTIVE', 'That summary is no longer active.');
            }

            $request->forceFill(['status' => AgentConfirmationRequest::STATUS_DECLINED, 'decision' => ConsentClassifier::DECLINE, 'active_key' => null])->save();
            AgentTransaction::whereKey($request->transaction_id)->update(['state' => AgentTransaction::STATE_OPEN, 'updated_at' => now()]);

            return $request;
        });
    }

    /**
     * @return array<string, mixed> Committed order facts
     *
     * @throws DraftChangeRejected
     */
    public function confirm(ToolContext $context, string $requestId): array
    {
        $inbound = $context->inboundMessageId ? Message::find($context->inboundMessageId) : null;
        $request = $this->ownedRequest($context, $requestId, false);
        $this->assertConfirmable($context, $request, $inbound);

        // Closed: the reply cannot place an order whatever it says, so consent is not read and the
        // summary is withdrawn instead of staying open to be confirmed again.
        if (! $this->orders->acceptsOrdersNow($context->business)) {
            $this->withdrawWhileClosed($context, $requestId);

            throw $this->closedRejection($context);
        }

        // Independent consent reading, outside any lock (it is a provider call).
        $assistantQuestion = Message::where('conversation_id', $request->conversation_id)
            ->where('direction', 'outbound')->where('sender_type', 'ai')
            ->where('id', '!=', $request->issued_message_id)
            ->where('created_at', '>=', $request->issued_at)
            ->where('created_at', '<=', $inbound->created_at)
            ->latest('created_at')->value('content');
        $consent = $this->classifier->classify($request->summary_text, $assistantQuestion, (string) $inbound->content, $context->metering);

        if ($consent['decision'] !== ConsentClassifier::AFFIRM) {
            $this->recordNonConsent($request, $consent);

            throw new DraftChangeRejected('CONSENT_NOT_GIVEN', match ($consent['decision']) {
                ConsentClassifier::DECLINE => 'The customer did not agree to place the order. The order was not placed and the summary is closed.',
                ConsentClassifier::MODIFY => 'The customer wants changes. Apply them, then request a new summary.',
                default => 'The customer\'s reply is not a clear confirmation. Ask them once, in their language, whether to place the order as summarised; any clear yes is enough, so never ask for a particular word or phrase.',
            }, ['decision' => $consent['decision']]);
        }

        $committed = DB::transaction(function () use ($context, $requestId, $inbound) {
            $this->lockConversation($context->conversationId());
            $request = $this->ownedRequest($context, $requestId, true);
            $transaction = AgentTransaction::whereKey($request->transaction_id)->lockForUpdate()->firstOrFail();
            $this->assertConfirmable($context, $request, $inbound);

            // Closed between the check above and this lock: withdraw, keep the draft, consume nothing.
            if (! $this->orders->acceptsOrdersNow($context->business)) {
                $this->reopen($transaction);

                return $this->closedRejection($context);
            }

            // The plan (or a platform switch) no longer includes WhatsApp AI ordering: only NEW order creation stops. The draft is kept,
            // nothing is consumed, and the customer is told the safe message. Orders already accepted are untouched.
            if (! $context->business->hasFeature('order_placement')) {
                $this->reopen($transaction);

                return new DraftChangeRejected('ORDER_PLACEMENT_DISABLED', 'Automated ordering is currently unavailable for this store, so nothing was placed. Tell the customer the restaurant team will help them directly.', [
                    'reason' => FeatureRefusal::forBusiness($context->business, 'order_placement'),
                ]);
            }

            // A selection that was disabled or deleted after the summary: the summary is
            // withdrawn (committed before the rejection is raised) and the draft is kept as is.
            try {
                $this->assertSelectionsAvailable($transaction, $context);
            } catch (DraftChangeRejected $rejected) {
                $this->reopen($transaction);

                return $rejected;
            }

            $snapshot = $this->drafts->snapshot($transaction, $context->business);
            if ($transaction->version !== $request->transaction_version || ! hash_equals($request->fingerprint, $this->drafts->fingerprint($snapshot))) {
                $this->drafts->supersedeConfirmations($transaction);
                throw new DraftChangeRejected('SUMMARY_STALE', 'The order changed after the summary was shown. Request a new summary.');
            }

            // A catalog price moved since the summary: never honour the old price or charge a
            // new one silently. The draft keeps the current prices, the summary is withdrawn and
            // the transaction is reopened; this commits before the rejection is raised.
            if ($this->drafts->repriceFromCatalog($transaction)) {
                $this->reopen($transaction);

                return new DraftChangeRejected('PRICES_CHANGED', 'Menu prices changed after the summary was shown, so nothing was placed. The order now uses the current prices: request a new summary and ask the customer to confirm it.');
            }

            // Unique: a message can consume at most one confirmation, and only once.
            $request->forceFill([
                'status' => AgentConfirmationRequest::STATUS_ACCEPTED,
                'decision' => ConsentClassifier::AFFIRM,
                'consumed_by_message_id' => $inbound->id,
                'active_key' => null,
            ])->save();

            try {
                $result = $this->orders->createFromCart(
                    $context->businessId(),
                    $context->conversationId(),
                    array_filter([
                        'fulfillment_type' => $snapshot['fulfillment_type'],
                        'delivery_address' => $snapshot['fulfillment_type'] === 'delivery' ? $snapshot['delivery_address'] : null,
                        'delivery_address_source' => $snapshot['fulfillment_type'] === 'delivery' ? 'trusted_programmatic' : null,
                        'area' => $snapshot['delivery']['area'] ?? null,
                        'payment_method' => $snapshot['payment_method'],
                    ], fn ($v) => $v !== null),
                    'agent-confirm:'.$request->id,
                    ServerIssuedAuthorizationContext::issue($context->businessId(), $context->conversationId(), ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER),
                );
            } catch (CommercialOrderRestrictedException $e) {
                // Ordering is unavailable for this restaurant right now (for example its prepaid wallet cannot hold the order's
                // commission). Nothing persists; the customer is told only the safe message.
                throw new DraftChangeRejected(CommercialOrderRestrictedException::ERROR_CODE, CommercialOrderRestrictedException::SAFE_MESSAGE);
            } catch (InvalidArgumentException $e) {
                // Business rules (closed, minimum order, unavailable item) reject the commit; nothing persists.
                $code = Str::before($e->getMessage(), ':');
                throw new DraftChangeRejected('ORDER_REJECTED', $code === $e->getMessage() ? $e->getMessage() : trim(Str::after($e->getMessage(), ':')), ['rejection_code' => $code]);
            }

            $order = RestaurantOrder::where('business_id', $context->businessId())
                ->where('conversation_id', $context->conversationId())
                ->with('items')
                ->findOrFail($result['order_id']);

            // createFromCart() reads the cart itself. The committed contents must equal the
            // summary the customer was actually shown, not a snapshot regenerated at commit time.
            $mismatches = $this->verifier->mismatches($order, (array) $request->summary);
            if ($mismatches !== []) {
                Log::critical('Agent order did not match its confirmed summary; commit rolled back.', [
                    'business_id' => $context->businessId(),
                    'confirmation_id' => (string) $request->id,
                    'mismatches' => $mismatches,
                ]);

                throw new DraftChangeRejected('ORDER_VERIFICATION_FAILED', 'The order could not be placed because it no longer matched the confirmed summary. Nothing was placed; review the order and request a new summary.');
            }

            $request->forceFill(['order_id' => $order->id])->save();
            $transaction->forceFill([
                'state' => AgentTransaction::STATE_COMMITTED,
                'committed_order_id' => $order->id,
                'active_key' => null,
            ])->save();

            return $this->orderFacts($order, $context);
        });

        if ($committed instanceof DraftChangeRejected) {
            throw $committed;
        }

        return $committed;
    }

    /** @throws DraftChangeRejected */
    private function assertSelectionsAvailable(AgentTransaction $transaction, ToolContext $context): void
    {
        $problems = $this->drafts->selectionProblems($transaction, $context->business);
        if ($problems !== []) {
            throw new DraftChangeRejected('SELECTIONS_UNAVAILABLE', 'Nothing was placed: '.implode(' ', array_column($problems, 'message')).' Nothing was removed from the order. Tell the customer, let them choose a replacement or remove it, then request a new summary.', ['problems' => $problems]);
        }
    }

    /** Withdraws the request's summary (if still outstanding) and keeps the draft, because the restaurant is closed. */
    private function withdrawWhileClosed(ToolContext $context, string $requestId): void
    {
        DB::transaction(function () use ($context, $requestId) {
            $this->lockConversation($context->conversationId());
            $request = $this->ownedRequest($context, $requestId, true);
            $transaction = AgentTransaction::whereKey($request->transaction_id)->lockForUpdate()->first();
            if ($transaction !== null && $request->active_key === AgentTransaction::ACTIVE) {
                $this->reopen($transaction);
            }
        });
    }

    private function closedRejection(ToolContext $context): DraftChangeRejected
    {
        $hours = $this->hours->resolve($context->business);
        $today = match (true) {
            ! empty($hours['is_closed_today']) => ' It is closed for the rest of today.',
            ! empty($hours['today_open_time']) && ! empty($hours['today_close_time']) => " Today's hours: {$hours['today_open_time']}-{$hours['today_close_time']}.",
            default => '',
        };

        return new DraftChangeRejected('BUSINESS_CLOSED', 'The restaurant is closed right now and is not accepting orders, so nothing was placed and no summary is open.'.$today.' The order is kept as it is. Tell the customer this once; do not ask them to confirm, and do not request a new summary until the restaurant is open.', array_filter([
            'today_open_time' => $hours['today_open_time'] ?? null,
            'today_close_time' => $hours['today_close_time'] ?? null,
        ]));
    }

    /** Withdraws the outstanding summary and reopens the draft for the customer's correction. */
    private function reopen(AgentTransaction $transaction): void
    {
        $this->drafts->supersedeConfirmations($transaction);
        $transaction->forceFill(['state' => AgentTransaction::STATE_OPEN, 'version' => $transaction->version + 1])->save();
    }

    /** @throws DraftChangeRejected */
    private function assertConfirmable(ToolContext $context, AgentConfirmationRequest $request, ?Message $inbound): void
    {
        if ($request->status === AgentConfirmationRequest::STATUS_PENDING_ISSUE) {
            throw new DraftChangeRejected('SUMMARY_NOT_SHOWN', 'The customer has not been shown this summary yet. Wait for their reply to it.');
        }
        if ($request->status !== AgentConfirmationRequest::STATUS_ISSUED || $request->active_key !== AgentTransaction::ACTIVE || $request->consumed_by_message_id !== null) {
            throw new DraftChangeRejected('CONFIRMATION_NOT_ACTIVE', 'That summary is no longer active (already used, replaced or cancelled).');
        }
        if ($request->expires_at->isPast()) {
            $request->forceFill(['status' => AgentConfirmationRequest::STATUS_EXPIRED, 'active_key' => null])->save();
            throw new DraftChangeRejected('SUMMARY_EXPIRED', 'The summary has expired. Request a new one.');
        }

        $issuedMessage = Message::where('conversation_id', $request->conversation_id)->find($request->issued_message_id);
        if (! $issuedMessage || ! in_array($issuedMessage->status, ['sent', 'delivered', 'read'], true)) {
            throw new DraftChangeRejected('SUMMARY_NOT_DELIVERED', 'The summary was not delivered to the customer.');
        }

        $isLaterCustomerMessage = $inbound !== null
            && (string) $inbound->conversation_id === $context->conversationId()
            && $inbound->direction === 'inbound'
            && (string) $inbound->id !== (string) $request->requested_by_message_id
            && $inbound->created_at->greaterThanOrEqualTo($request->issued_at)
            && ! in_array((string) $inbound->id, (array) ($request->preexisting_inbound_ids ?? []), true);
        if (! $isLaterCustomerMessage) {
            throw new DraftChangeRejected('NO_REPLY_TO_SUMMARY', 'Only the customer\'s reply after seeing the summary can confirm it.');
        }
    }

    private function recordNonConsent(AgentConfirmationRequest $request, array $consent): void
    {
        DB::transaction(function () use ($request, $consent) {
            $this->lockConversation((string) $request->conversation_id);
            $locked = AgentConfirmationRequest::whereKey($request->id)->lockForUpdate()->first();
            if (! $locked || $locked->active_key !== AgentTransaction::ACTIVE) {
                return;
            }

            $declined = $consent['decision'] === ConsentClassifier::DECLINE;
            $locked->forceFill([
                'decision' => $consent['decision'],
                'decision_reason' => $consent['reason'],
                'status' => $declined ? AgentConfirmationRequest::STATUS_DECLINED : $locked->status,
                'active_key' => $declined ? null : $locked->active_key,
            ])->save();

            if ($declined) {
                AgentTransaction::whereKey($locked->transaction_id)->update(['state' => AgentTransaction::STATE_OPEN, 'updated_at' => now()]);
            }
        });
    }

    /**
     * Lock order shared with OrderDraftService::mutate(): conversation, then
     * transaction, then confirmation request. Taking the conversation first
     * serialises every writer for a conversation and prevents lock-order deadlocks.
     */
    private function lockConversation(string $conversationId): void
    {
        Conversation::whereKey($conversationId)->lockForUpdate()->firstOrFail();
    }

    private function ownedRequest(ToolContext $context, string $requestId, bool $lock): AgentConfirmationRequest
    {
        $query = AgentConfirmationRequest::whereKey($requestId)
            ->where('business_id', $context->businessId())
            ->where('conversation_id', $context->conversationId());
        $request = ($lock ? $query->lockForUpdate() : $query)->first();

        if (! $request) {
            throw new DraftChangeRejected('CONFIRMATION_NOT_FOUND', 'No such order summary for this conversation.');
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function orderFacts(RestaurantOrder $order, ToolContext $context): array
    {
        $method = collect($this->payments->getEnabledMethods($context->business))->firstWhere('code', $order->payment_method);
        $receipt = BusinessPaymentMethodService::receiptState($order);
        // Account details and the owner's note matter only while the customer still has to pay and send a receipt.
        $payNow = $method !== null && BusinessPaymentMethodService::requiresReceipt($method['code']) && BusinessPaymentMethodService::receiptOutstanding($receipt);
        $note = $payNow ? trim((string) ($this->payments->resolve($context->business)['instructions'] ?? '')) : '';

        return array_filter([
            'order_number' => $order->order_number,
            'status' => $order->status,
            'total' => (float) $order->total,
            'fulfillment_type' => $order->fulfillment_type,
            'payment_method' => $method['name'] ?? $order->payment_method,
            'payment_status' => $order->payment_status,
            'payment_instructions' => $payNow ? ($method['details'] ?: null) : null,
            // Free text from the restaurant: it never changes the payment facts above or receipt_required.
            'restaurant_payment_note' => $note !== '' ? $note : null,
            // Policy for the method, and where this order's receipt actually stands (e.g. on a replayed confirmation).
            'receipt_required' => BusinessPaymentMethodService::requiresReceipt($order->payment_method),
            'receipt_status' => $receipt,
        ], fn ($v) => $v !== null);
    }
}
