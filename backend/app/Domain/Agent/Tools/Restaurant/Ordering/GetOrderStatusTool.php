<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Models\RestaurantOrder;

/**
 * Read-only status of the customer's placed orders, from the canonical order
 * records. Scoped to this business and this conversation's customer, so an
 * order number belonging to anyone else is simply not found. The model cannot
 * change a status here.
 */
class GetOrderStatusTool implements AgentTool
{
    private const LABELS = [
        'pending' => 'received, waiting for the restaurant',
        'new' => 'received, waiting for the restaurant to accept',
        'confirmed' => 'accepted by the restaurant',
        'preparing' => 'being prepared',
        'ready' => 'ready',
        'completed' => 'completed',
        'cancelled' => 'cancelled',
    ];

    public function name(): string
    {
        return 'get_order_status';
    }

    public function description(): string
    {
        return 'Look up the status of the customer\'s placed orders: their current active orders, or one earlier order by its order number. Read-only; it never changes an order.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'order_number' => ['type' => 'STRING', 'description' => 'Optional order number the customer gave, e.g. OP-0012.', 'maxLength' => 40],
            ],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Read;
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        $conversation = $context->conversation;
        $orders = RestaurantOrder::where('business_id', $context->businessId())
            ->where(fn ($q) => $conversation->customer_id
                ? $q->where('customer_id', $conversation->customer_id)
                : $q->where('conversation_id', $conversation->id))
            ->with('items');

        $number = isset($arguments['order_number']) ? trim((string) $arguments['order_number']) : '';
        if ($number !== '') {
            $order = (clone $orders)->whereRaw('UPPER(order_number) = ?', [mb_strtoupper($number)])->first();

            return $order === null
                ? ToolResult::notFound("No order {$number} was found for this customer.")
                : ToolResult::ok(['orders' => [$this->present($order)]]);
        }

        // "Active" means placed recently. An order that is still open after a day or more was most likely never
        // closed by the restaurant; listing it as active would only confuse the customer. It stays reachable by its
        // order number, and the assistant is told how many such orders exist.
        $hours = max(0, (int) config('agent.kernel.active_orders_hours', 24));
        $open = (clone $orders)->whereIn('status', RestaurantOrderStateMachine::activeStatuses());
        $recent = $hours > 0 ? (clone $open)->where('created_at', '>=', now()->subHours($hours)) : (clone $open);
        $active = $recent->latest()->limit(5)->get();
        $older = $hours > 0 ? (clone $open)->where('created_at', '<', now()->subHours($hours))->count() : 0;
        $olderNote = $older > 0
            ? ['older_open_orders' => $older, 'note' => "{$older} older order(s) are still open at the restaurant and are not listed. Give details only if the customer names an order number; otherwise tell them the restaurant can help with older orders."]
            : [];
        if ($active->isNotEmpty()) {
            return ToolResult::ok(['active_orders' => $active->map(fn ($o) => $this->present($o))->all()] + $olderNote);
        }

        $latest = (clone $orders)->latest()->first();

        return $latest === null
            ? ToolResult::notFound('This customer has no placed orders.')
            : ToolResult::ok(['active_orders' => [], 'most_recent_order' => $this->present($latest)] + $olderNote);
    }

    /** @return array<string, mixed> */
    private function present(RestaurantOrder $order): array
    {
        return array_filter([
            'order_number' => $order->order_number,
            'status' => $order->status,
            'status_meaning' => self::LABELS[$order->status] ?? null,
            'fulfillment_type' => $order->fulfillment_type,
            'payment_status' => $order->payment_status,
            'total' => (float) $order->total,
            'placed_at' => $order->created_at?->toIso8601String(),
            'items' => $order->items->map(fn ($i) => trim($i->quantity.' x '.$i->item_name_snapshot.($i->variant_name_snapshot ? " ({$i->variant_name_snapshot})" : '')))->all(),
        ], fn ($v) => $v !== null);
    }
}
