<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;

class CancelCheckoutTool extends OrderTool
{
    public function __construct(OrderDraftService $drafts, private readonly CheckoutService $checkout)
    {
        parent::__construct($drafts);
    }

    public function name(): string
    {
        return 'cancel_checkout';
    }

    public function description(): string
    {
        return 'Close the pending summary when the customer does not want to place the order now. Their items stay in the order for later changes.';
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
        return ToolTier::Draft;
    }

    protected function handle(array $arguments, ToolContext $context): ToolResult
    {
        $this->checkout->cancel($context, $arguments['confirmation_id']);

        return ToolResult::ok(['summary_closed' => true, 'order' => $this->present($context)]);
    }
}
