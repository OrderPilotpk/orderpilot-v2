<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Restaurant\DraftChangeRejected;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\AgentTransaction;
use App\Models\Cart;
use App\Models\CartItem;
use Illuminate\Support\Facades\Config;

/**
 * Changes the quantity of an existing order line, or removes it. Lines are
 * addressed by the line_id the backend returned, never by name.
 */
class ChangeOrderLineTool extends OrderTool
{
    public function __construct(OrderDraftService $drafts, private readonly RestaurantCartService $carts)
    {
        parent::__construct($drafts);
    }

    public function name(): string
    {
        return 'change_order_line';
    }

    public function description(): string
    {
        return 'Change the quantity of a line already in the order, or remove it (action "remove"). Use the line_id from the current order. To swap an item or change its size, remove the line and add the new one.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'line_id' => ['type' => 'STRING', 'maxLength' => 64],
                'action' => ['type' => 'STRING', 'enum' => ['set_quantity', 'remove']],
                'quantity' => ['type' => 'INTEGER', 'description' => 'New quantity for set_quantity.', 'minimum' => 1, 'maximum' => (int) Config::get('agent.ordering.max_quantity', 50)],
            ],
            'required' => ['line_id', 'action'],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Draft;
    }

    protected function handle(array $arguments, ToolContext $context): ToolResult
    {
        if ($arguments['action'] === 'set_quantity' && ! isset($arguments['quantity'])) {
            throw new DraftChangeRejected('QUANTITY_REQUIRED', 'Give the new quantity.');
        }
        if ($this->drafts->live($context->conversationId()) === null) {
            throw new DraftChangeRejected('ORDER_EMPTY', 'There is no order to change.');
        }

        $transaction = $this->drafts->mutate($context, function (AgentTransaction $transaction, Cart $cart) use ($arguments) {
            $line = CartItem::where('cart_id', $cart->id)->find($arguments['line_id']);
            if (! $line) {
                throw new DraftChangeRejected('LINE_NOT_FOUND', 'No such line in the current order. Use a line_id from the current order.');
            }

            $arguments['action'] === 'remove'
                ? $this->carts->removeItem($cart, (string) $line->id)
                : $this->carts->updateQuantity($cart, (string) $line->id, (int) $arguments['quantity']);
        });

        return ToolResult::ok(['order' => $this->present($context, $transaction)]);
    }
}
