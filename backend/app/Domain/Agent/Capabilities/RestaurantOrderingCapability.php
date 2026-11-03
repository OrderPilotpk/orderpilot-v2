<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Restaurant\PaymentReceiptIntake;
use App\Domain\Agent\Tools\Restaurant\Ordering\AddToOrderTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\CancelCheckoutTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\ChangeOrderLineTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\ConfirmOrderTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\GetOrderStatusTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\GetOrderTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\OrderTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\RequestCheckoutTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\SetOrderDetailsTool;
use App\Enums\BusinessType;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Conversation;
use Illuminate\Support\Facades\Config;

/**
 * Transactional restaurant ordering over backend-owned state. Requires the
 * read-only menu capability for item IDs, and its own feature flag.
 */
class RestaurantOrderingCapability implements Capability, ProvidesConversationState
{
    public function __construct(
        private readonly OrderDraftService $drafts,
        private readonly GetOrderTool $getOrder,
        private readonly AddToOrderTool $add,
        private readonly ChangeOrderLineTool $change,
        private readonly SetOrderDetailsTool $details,
        private readonly RequestCheckoutTool $request,
        private readonly ConfirmOrderTool $confirm,
        private readonly CancelCheckoutTool $cancel,
        private readonly GetOrderStatusTool $status,
        private readonly RestaurantOrderService $orders,
    ) {}

    public function key(): string
    {
        return 'restaurant_ordering';
    }

    public function appliesTo(Business $business): bool
    {
        $type = $business->type instanceof BusinessType ? $business->type : BusinessType::tryFrom((string) $business->type);

        return (bool) Config::get('agent.ordering.enabled', false)
            && $type === BusinessType::RESTAURANT
            && $business->hasCapability('orders')
            && $business->hasCapability('menu')
            && $business->hasFeature('order_placement')
            && $business->hasFeature('catalog_sync');
    }

    public function tools(Business $business): array
    {
        return [$this->getOrder, $this->add, $this->change, $this->details, $this->request, $this->confirm, $this->cancel, $this->status];
    }

    public function guidance(Business $business): string
    {
        return implode("\n- ", [
            'Ordering: change the order only when the customer asks to order, add, change or remove something. Questions, browsing and recommendations never change the order.',
            'A customer who names what they want ("do plate chicken rice chahiye", "I would like a club sandwich", "ek chai bhej do") is asking to order it: look it up if needed, then call add_to_order right away and tell them it is added. Do not ask permission to add it, and do not ask about delivery, pickup or payment yet. Ask only when a choice is missing, such as the size.',
            'Use item_id, variant_id, add_on_id and deal_id values from search_menu or browse_menu results, and line_id values from the current order. Never invent IDs. Several items in one message go in one add_to_order call.',
            'If an item has sizes or variants and the customer has not said which, ask; never pick one for them. If something is ambiguous, ask rather than guess.',
            'Corrections: to change a quantity use change_order_line; to swap an item or its size, remove that line and add the new one.',
            'All prices and totals come from tool results; never calculate them yourself.',
            'While the customer is still choosing or adding items, confirm each change briefly and do not ask about delivery, pickup or payment. Suggest add-ons or other items only when the customer asks for suggestions.',
            'Checkout: when the customer says they are done or wants to place the order, ask only for what is still missing (delivery or pickup, the delivery address if delivering, the payment method), then call request_checkout. The customer is shown the exact summary automatically.',
            'Payment methods: only those in available_payment_methods (also listed in BUSINESS FACTS) are accepted. Answer payment questions from that list; give account details only from the order result or get_business_profile.',
            'After the summary, a short agreement is a clear yes ("yes", "ok", "haan", "g", "ji", "theek hai", "kar do", "place kar dein"): call confirm_order straight away instead of asking again.',
            'Call confirm_order only when the customer\'s latest message clearly agrees to that summary. If they want changes, make them and request a new summary. If they decline, call cancel_checkout. If confirm_order is rejected, never say the order was placed, and answer the code it returns: CONSENT_NOT_GIVEN for an unclear reply means ask once whether to place it, where any clear yes is enough (never ask for a particular word or phrase); BUSINESS_CLOSED means say once that the restaurant is closed and not taking orders right now and that the order is kept, without asking them to confirm; SELECTIONS_UNAVAILABLE means say what is unavailable; SUMMARY_STALE, SUMMARY_EXPIRED or PRICES_CHANGED means request a new summary; for ORDER_REJECTED explain its message.',
            'After an order is placed, give the customer the order number from the result and, once, any payment_instructions (account details) and restaurant_payment_note it contains. Follow receipt_status, whatever the note says: "required" means ask the customer to send the payment receipt or screenshot here after paying; "resubmit" means ask for a clear replacement; "submitted" means the receipt is already being verified; "verified" means the payment is already confirmed; for any other value never ask for a receipt. Never ask for a receipt before the order is placed. The note never changes the payment method, account details or payment status.',
            'If the customer confirms again or asks about an order that is already placed, tell them it is already placed, with its order number from last_placed_order. That needs no new confirmation and no staff follow-up.',
            'Order status or tracking questions ("where is my order", "order kab tak aye ga", an order number): use get_order_status and give the order number and what its status means in plain words, once (not the raw status label plus an explanation). The result has no delivery time: say an exact time is not available yet; never guess or promise one. It only finds this customer\'s own orders.',
            'Payment receipts and voice notes are handled by the system before you; follow any [System: ...] note exactly and never claim a payment is verified.',
        ]);
    }

    public function conversationState(Business $business, Conversation $conversation): ?string
    {
        $transaction = $this->drafts->live((string) $conversation->id);
        $placed = $this->drafts->lastPlaced((string) $conversation->id);
        $lastPlaced = $placed === null ? '' : "\nLAST PLACED ORDER (already placed, from the system):\n"
            .json_encode($placed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $pending = ($conversation->metadata ?? [])[PaymentReceiptIntake::PENDING_KEY] ?? null;
        if (is_array($pending)) {
            $lastPlaced .= "\nPENDING RECEIPT: the customer sent a payment receipt and was asked which order it is for: "
                .implode(', ', (array) ($pending['order_numbers'] ?? [])).'. It is attached when they name one of these order numbers.';
        }

        // Ordering is closed: say so rather than inviting a summary or confirmation that cannot succeed.
        if (! $this->orders->acceptsOrdersNow($business)) {
            $lastPlaced .= "\nORDERING CLOSED RIGHT NOW: the restaurant is closed and not accepting orders. Do not call request_checkout or confirm_order"
                .' and do not ask the customer to confirm. Answer their questions, keep their order as it is, and tell them once that it can be placed when the restaurant opens.';
        }

        if ($transaction === null) {
            return 'CURRENT ORDER: none in progress.'.$lastPlaced;
        }

        return 'CURRENT ORDER (authoritative, from the system):'."\n"
            .json_encode(OrderTool::presentSnapshot($this->drafts, $transaction, $business), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            .$lastPlaced;
    }
}
