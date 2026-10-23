<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;

class RequestCheckoutTool extends OrderTool
{
    public const SIGNAL = 'checkout_summary';

    public function __construct(OrderDraftService $drafts, private readonly CheckoutService $checkout)
    {
        parent::__construct($drafts);
    }

    public function name(): string
    {
        return 'request_checkout';
    }

    public function description(): string
    {
        return 'When the order has items, fulfillment, address (for delivery) and payment, prepare the final summary. The system sends the exact summary to the customer just before your reply; your reply should ask them to confirm, then wait for their answer.';
    }

    public function parameters(): array
    {
        return ['type' => 'OBJECT', 'properties' => (object) []];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Draft;
    }

    protected function handle(array $arguments, ToolContext $context): ToolResult
    {
        $request = $this->checkout->request($context);

        return ToolResult::ok([
            'confirmation_id' => (string) $request->id,
            'summary' => $request->summary_text,
            'next' => 'The summary is delivered to the customer automatically. Do not repeat totals; ask them to confirm or tell you what to change.',
        ], [self::SIGNAL => (string) $request->id]);
    }
}
