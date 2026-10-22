<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Restaurant\DraftChangeRejected;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Business;
use InvalidArgumentException;

/**
 * Shared behaviour for ordering tools: every result carries the backend's
 * current view of the order, so the model never relies on its own arithmetic
 * or memory of the cart.
 */
abstract class OrderTool implements AgentTool
{
    public function __construct(protected readonly OrderDraftService $drafts) {}

    final public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            return $this->handle($arguments, $context);
        } catch (DraftChangeRejected $e) {
            return ToolResult::rejected($e->getMessage(), ['code' => $e->reasonCode] + $e->details + $this->current($context));
        } catch (InvalidArgumentException $e) {
            // Domain validation from the cart/order services (availability, bounds, closed store).
            return ToolResult::rejected($e->getMessage(), $this->current($context));
        }
    }

    /**
     * The live order, or, when there is none, the order already placed in this
     * conversation, so a rejected repeat confirmation is explained from facts.
     *
     * @return array<string, mixed>
     */
    protected function current(ToolContext $context): array
    {
        $order = $this->present($context);

        return array_filter([
            'order' => $order,
            'last_placed_order' => $order === null ? $this->drafts->lastPlaced($context->conversationId()) : null,
        ], fn ($v) => $v !== null);
    }

    abstract protected function handle(array $arguments, ToolContext $context): ToolResult;

    /** @return array<string, mixed>|null */
    protected function present(ToolContext $context, ?AgentTransaction $transaction = null): ?array
    {
        $transaction ??= $this->drafts->live($context->conversationId());
        if ($transaction === null) {
            return null;
        }

        return self::presentSnapshot($this->drafts, $transaction, $context->business);
    }

    /** @return array<string, mixed> */
    public static function presentSnapshot(OrderDraftService $drafts, AgentTransaction $transaction, Business $business): array
    {
        $snapshot = $drafts->snapshot($transaction, $business);
        $pending = AgentConfirmationRequest::where('transaction_id', $transaction->id)
            ->where('active_key', AgentTransaction::ACTIVE)->first();

        return array_filter([
            'lines' => array_map(fn (array $l) => array_filter([
                'line_id' => $l['line_id'],
                'name' => $l['name'],
                'variant' => $l['variant'],
                'quantity' => $l['quantity'],
                'unit_price' => $l['unit_price'],
                'add_ons' => array_map(fn ($a) => ['name' => $a['name'], 'quantity' => $a['quantity'], 'price' => $a['price']], $l['add_ons']) ?: null,
                'line_total' => $l['line_total'],
            ], fn ($v) => $v !== null), $snapshot['lines']),
            'subtotal' => $snapshot['subtotal'],
            'fulfillment_type' => $snapshot['fulfillment_type'],
            'delivery_address' => $snapshot['delivery_address'],
            'delivery' => $snapshot['delivery'],
            'delivery_fee' => $snapshot['delivery_fee'],
            'total' => $snapshot['total'],
            'payment_method' => $snapshot['payment_method_name'],
            'missing_for_checkout' => $drafts->missing($snapshot),
            'available_fulfillment_types' => $drafts->enabledFulfillmentTypes($business),
            'available_payment_methods' => $drafts->enabledPaymentMethods($business),
            'pending_confirmation' => $pending ? ['confirmation_id' => (string) $pending->id, 'status' => $pending->status] : null,
        ], fn ($v) => $v !== null);
    }
}
