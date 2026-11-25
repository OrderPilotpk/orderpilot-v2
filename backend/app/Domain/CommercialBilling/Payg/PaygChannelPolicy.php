<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\RestaurantOrder;
use App\Models\WalletReservation;
use Carbon\CarbonInterface;
use Throwable;

/**
 * The ONE place that answers "is this channel charged commission for this restaurant?". It reads the `billable_sources` of the
 * pricing version in force (the restaurant's own version, built from the SuperAdmin's global terms, or a custom version a
 * SuperAdmin set by hand), or of the version pinned when an order was accepted, so a policy change never alters an order that
 * was already accepted. Everything that charges, holds, reverses or gates on a channel asks here.
 *
 * Only real channels count (PaygChannels); manual, admin, test, ambiguous and unsupported orders are never charged.
 */
final class PaygChannelPolicy
{
    public function __construct(
        private readonly PaygPricingResolver $pricing,
        private readonly CommercialPricingVersionService $versions,
    ) {}

    /**
     * Whether a pricing version charges a channel. WhatsApp follows the version's own `billable_sources`, as it always has. Web and
     * dine-in are charged ONLY by a version built from the SuperAdmin's global terms (payg_global): a price set by hand for one
     * restaurant (override or legacy) keeps charging WhatsApp only, whatever sources it lists, until per-restaurant channel
     * overrides are built on purpose.
     */
    public function versionCharges(?BusinessBillingPricingVersion $version, ?string $channel): bool
    {
        if ($version === null || $channel === null || ! PaygChannels::isKnown($channel) || ! in_array($channel, (array) ($version->billable_sources ?? []), true)) {
            return false;
        }

        return $channel === PaygChannels::WHATSAPP || $version->pricing_source === PaygPricingResolver::SOURCE_GLOBAL;
    }

    /** The channels a pricing version charges (real channels only, registry order). @return list<string> */
    public function chargedChannels(?BusinessBillingPricingVersion $version): array
    {
        return $version === null ? [] : array_values(array_filter(PaygChannels::keys(), fn (string $k) => $this->versionCharges($version, $k)));
    }

    /**
     * Whether a channel (a key, or an order) is charged for a restaurant. For an order that already holds wallet funds this is
     * the version pinned at acceptance; otherwise it is what a NEW order would be priced with at $at (default now).
     */
    public function isCharged(Business|string $business, string|RestaurantOrder $channel, ?CarbonInterface $at = null): bool
    {
        $key = $channel instanceof RestaurantOrder ? PaygChannels::forOrder($channel) : $channel;
        if ($key === null) {
            return false;
        }
        if ($channel instanceof RestaurantOrder && ($pinned = $this->pinnedVersion($channel)) !== null) {
            return $this->versionCharges($pinned, $key);
        }

        $version = $this->versionFor($business, $at ?? now());
        if ($version === null) {
            // The pricing cannot be read: fail closed for the launch channel (WhatsApp keeps needing funds, as before), and keep web and
            // dine-in free, as they were before channels became a setting.
            return in_array($key, PaygChannels::DEFAULT_BILLABLE, true);
        }

        return $this->versionCharges($version, $key);
    }

    /** The channels charged for a restaurant right now (what a new order would be priced with). @return list<string> */
    public function chargedChannelsFor(Business|string $business, ?CarbonInterface $at = null): array
    {
        return $this->chargedChannels($this->versionFor($business, $at ?? now()));
    }

    /**
     * Whether the order's channel was charged under the restaurant's pricing when the order was created (the stored version in
     * force then). An order accepted while its channel was free is never charged later, however the SuperAdmin changes the
     * channels afterwards: a channel switched on never charges retroactively.
     */
    public function chargedWhenAccepted(RestaurantOrder $order): bool
    {
        $key = PaygChannels::forOrder($order);
        if ($key === null) {
            return false;
        }
        $at = $order->created_at ?? $order->placed_at ?? now();
        $version = $this->versions->resolve((string) $order->business_id, $at);
        if ($version === null) {
            // Nothing recorded: keep the launch behaviour (WhatsApp is the only channel that was ever held for).
            return in_array($key, PaygChannels::DEFAULT_BILLABLE, true);
        }

        return $this->versionCharges($version, $key);
    }

    private function versionFor(Business|string $business, CarbonInterface $at): ?BusinessBillingPricingVersion
    {
        $model = $business instanceof Business ? $business : Business::withoutGlobalScopes()->find($business);
        if (! $model) {
            return null;
        }
        try {
            return $this->pricing->previewFor($model, $at);
        } catch (Throwable) {
            return null;
        }
    }

    private function pinnedVersion(RestaurantOrder $order): ?BusinessBillingPricingVersion
    {
        $pin = WalletReservation::withoutGlobalScopes()
            ->where('business_id', $order->business_id)->where('source_type', WalletService::SOURCE_ORDER)->where('source_id', (string) $order->id)
            ->value('pricing_version_id');

        return $pin ? BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $order->business_id)->find($pin) : null;
    }
}
