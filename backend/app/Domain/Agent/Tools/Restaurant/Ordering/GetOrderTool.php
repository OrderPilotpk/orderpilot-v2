<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;

class GetOrderTool extends OrderTool
{
    public function name(): string
    {
        return 'get_order';
    }

    public function description(): string
    {
        return 'Get the customer\'s current order: lines with line_ids, backend totals, choices still missing for checkout, and any summary awaiting their confirmation.';
    }

    public function parameters(): array
    {
        return ['type' => 'OBJECT', 'properties' => (object) []];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Read;
    }

    protected function handle(array $arguments, ToolContext $context): ToolResult
    {
        $order = $this->present($context);

        return $order === null
            ? ToolResult::notFound('The customer has no order in progress.', [
                'available_fulfillment_types' => $this->drafts->enabledFulfillmentTypes($context->business),
                'available_payment_methods' => $this->drafts->enabledPaymentMethods($context->business),
            ])
            : ToolResult::ok(['order' => $order]);
    }
}
