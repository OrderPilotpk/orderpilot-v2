<?php

namespace App\Domain\CommercialBilling;

use App\Models\BusinessBillingPricingVersion;
use App\Models\RestaurantOrder;

final class CommercialOrderEligibilityService
{
    public function __construct(
        private readonly CommercialSourceNormalizer $sources,
        private readonly CommercialPricingVersionService $pricing,
    ) {}

    /** @return array{eligible: bool, reason: string, source: array<string, mixed>, pricing: ?BusinessBillingPricingVersion} */
    public function evaluate(RestaurantOrder $order): array
    {
        $source = $this->sources->normalize($order);
        if ((bool) $order->is_test) {
            return $this->result(false, 'test_order', $source, null);
        }
        if ($order->status !== 'completed') {
            return $this->result(false, 'charge_trigger_not_reached', $source, null);
        }
        if ($order->completed_at === null) {
            return $this->result(false, 'completed_at_missing', $source, null);
        }
        if (! $source['billable']) {
            return $this->result(false, (string) $source['reason'], $source, null);
        }

        $pricing = $this->pricing->resolve((string) $order->business_id, $order->completed_at);
        if (! $pricing) {
            return $this->result(false, 'missing_pricing', $source, null);
        }
        if ($pricing->charge_trigger !== 'completed') {
            return $this->result(false, 'charge_trigger_not_supported', $source, $pricing);
        }
        if (! in_array($source['source'], $pricing->billable_sources ?? [], true)) {
            return $this->result(false, 'source_not_billable_by_policy', $source, $pricing);
        }

        return $this->result(true, 'eligible', $source, $pricing);
    }

    /** @return array{eligible: bool, reason: string, source: array<string, mixed>, pricing: ?BusinessBillingPricingVersion} */
    private function result(bool $eligible, string $reason, array $source, ?BusinessBillingPricingVersion $pricing): array
    {
        return compact('eligible', 'reason', 'source', 'pricing');
    }
}
