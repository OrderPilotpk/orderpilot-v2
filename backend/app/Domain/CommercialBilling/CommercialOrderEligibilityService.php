<?php

namespace App\Domain\CommercialBilling;

use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\BusinessBillingPricingVersion;
use App\Models\RestaurantOrder;
use App\Models\WalletReservation;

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

        // An order on the prepaid wallet path keeps the pricing version pinned when it was accepted. Every other
        // order is priced, exactly as before, with the version in force when it was completed.
        $pricing = $this->pinnedPricing($order) ?? $this->pricing->resolve((string) $order->business_id, $order->completed_at);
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

    private function pinnedPricing(RestaurantOrder $order): ?BusinessBillingPricingVersion
    {
        $pin = WalletReservation::withoutGlobalScopes()
            ->where('business_id', $order->business_id)->where('source_type', WalletService::SOURCE_ORDER)->where('source_id', (string) $order->id)
            ->value('pricing_version_id');

        return $pin ? BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $order->business_id)->find($pin) : null;
    }

    /** @return array{eligible: bool, reason: string, source: array<string, mixed>, pricing: ?BusinessBillingPricingVersion} */
    private function result(bool $eligible, string $reason, array $source, ?BusinessBillingPricingVersion $pricing): array
    {
        return compact('eligible', 'reason', 'source', 'pricing');
    }
}
