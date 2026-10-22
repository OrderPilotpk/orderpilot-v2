<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;

/**
 * The only path to an order. The model's call is a claim of consent; the
 * backend independently verifies it (see CheckoutService::confirm).
 */
class ConfirmOrderTool extends OrderTool
{
    public function __construct(OrderDraftService $drafts, private readonly CheckoutService $checkout)
    {
        parent::__construct($drafts);
    }

    public function name(): string
    {
        return 'confirm_order';
    }

    public function description(): string
    {
        return 'Place the order, only when the customer\'s latest message clearly agrees to the summary they were shown. Never call it in the same turn as request_checkout.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'confirmation_id' => ['type' => 'STRING', 'maxLength' => 64],
            ],
            'required' => ['confirmation_id'],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Commit;
    }

    protected function handle(array $arguments, ToolContext $context): ToolResult
    {
        return ToolResult::ok(['order_placed' => true] + $this->checkout->confirm($context, $arguments['confirmation_id']));
    }
}
