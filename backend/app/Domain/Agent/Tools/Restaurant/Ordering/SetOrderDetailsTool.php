<?php

namespace App\Domain\Agent\Tools\Restaurant\Ordering;

use App\Domain\Agent\Restaurant\DraftChangeRejected;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Models\AgentTransaction;
use App\Models\Cart;
use App\Services\DeliveryZoneService;

/**
 * Sets how the order is fulfilled, where it is delivered and how it is paid.
 * Each field is validated against the tenant's configuration; the delivery fee
 * is always priced by DeliveryZoneService.
 */
class SetOrderDetailsTool extends OrderTool
{
    public function __construct(OrderDraftService $drafts, private readonly DeliveryZoneService $zones)
    {
        parent::__construct($drafts);
    }

    public function name(): string
    {
        return 'set_order_details';
    }

    public function description(): string
    {
        return 'Record the customer\'s choice of delivery or pickup, their delivery address, and/or payment method (a code from available_payment_methods). Only set what the customer actually said.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'fulfillment_type' => ['type' => 'STRING', 'enum' => ['delivery', 'pickup']],
                'delivery_address' => ['type' => 'STRING', 'description' => 'Full address as the customer gave it.', 'minLength' => 5, 'maxLength' => 300],
                'payment_method' => ['type' => 'STRING', 'description' => 'Payment method code.', 'maxLength' => 40],
            ],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Draft;
    }

    protected function handle(array $arguments, ToolContext $context): ToolResult
    {
        if ($arguments === []) {
            throw new DraftChangeRejected('NOTHING_TO_SET', 'Provide at least one of fulfillment_type, delivery_address or payment_method.');
        }

        $business = $context->business;
        if (isset($arguments['fulfillment_type']) && ! in_array($arguments['fulfillment_type'], $this->drafts->enabledFulfillmentTypes($business), true)) {
            throw new DraftChangeRejected('FULFILLMENT_UNAVAILABLE', ucfirst($arguments['fulfillment_type']).' is not offered.', ['available' => $this->drafts->enabledFulfillmentTypes($business)]);
        }

        if (isset($arguments['payment_method'])) {
            $codes = array_column($this->drafts->enabledPaymentMethods($business), 'code');
            if (! in_array($arguments['payment_method'], $codes, true)) {
                throw new DraftChangeRejected('PAYMENT_METHOD_UNAVAILABLE', 'That payment method is not accepted.', ['available' => $this->drafts->enabledPaymentMethods($business)]);
            }
        }

        if (isset($arguments['delivery_address'])) {
            $quote = $this->zones->quote($business, $arguments['delivery_address']);
            if (($quote['is_eligible'] ?? true) === false || $quote['fee'] === null) {
                throw new DraftChangeRejected('ADDRESS_NOT_DELIVERABLE', 'The restaurant does not deliver to that address, or the area could not be matched. Ask for the area or offer pickup.', [
                    'delivery_areas' => array_values(array_filter(array_map(fn ($z) => $z['name'] ?? null, (array) ($business->metadata['delivery_zones'] ?? [])))),
                ]);
            }
        }

        $transaction = $this->drafts->mutate($context, function (AgentTransaction $transaction, Cart $cart) use ($arguments) {
            $transaction->forceFill(array_filter([
                'fulfillment_type' => $arguments['fulfillment_type'] ?? null,
                'delivery_address' => isset($arguments['delivery_address']) ? trim($arguments['delivery_address']) : null,
                'payment_method' => $arguments['payment_method'] ?? null,
            ], fn ($v) => $v !== null));
        });

        return ToolResult::ok(['order' => $this->present($context, $transaction)]);
    }
}
