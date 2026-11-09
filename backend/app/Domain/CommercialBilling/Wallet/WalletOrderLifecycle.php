<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialMoney;
use App\Domain\CommercialBilling\CommercialSourceNormalizer;
use App\Domain\CommercialBilling\EligibleOrderValueCalculator;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatementItem;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\WalletReservation;
use App\Models\WalletTransaction;

/**
 * Maps a restaurant order's real lifecycle onto the wallet:
 *
 *   accepted and still open      -> reserveForOrder      pins the pricing version in force now and holds that fee
 *   order value changed          -> syncReservationForOrder   resizes the hold to the new fee (needs available funds)
 *   completed and charged        -> settleForOrder       debits the fee the billing entry charged (never above the hold)
 *   cancelled or rejected (open) -> releaseForOrder      gives the held funds back
 *   refunded or cancelled later  -> reverseSettlement    undoes the debit, with a reason
 *
 * Pricing is fixed at acceptance. From then on the order's fee is calculated with that same version, whatever the
 * SuperAdmin changes later: CommercialOrderEligibilityService reads the pin for any order that has a hold, so the
 * billing entry, the hold and the debit all agree. An order accepted during the free trial stays free even if it is
 * completed after the trial ended, and an order accepted after is priced at the paid rate. Orders without a hold
 * (the legacy postpaid path) are priced exactly as before, at completion.
 *
 * Not called from order creation or completion yet; a later phase wires it in. Orders on this path are excluded from
 * weekly statements (CommercialStatementService), and an order already on a statement is refused here.
 */
final class WalletOrderLifecycle
{
    private const OPEN_STATUSES = ['new', 'pending', 'confirmed', 'preparing', 'ready'];

    private const NOT_FULFILLED_STATUSES = ['cancelled', 'rejected'];

    public function __construct(
        private readonly WalletService $wallet,
        private readonly EligibleOrderValueCalculator $values,
        private readonly CommercialSourceNormalizer $sources,
        private readonly BillingModeService $modes,
        private readonly PaygPricingResolver $payg,
    ) {}

    /**
     * The fee this order costs, calculated with the pricing version pinned at acceptance when the order has a hold, and
     * otherwise with the version in force now (what a new hold would pin). The same percentage, floor and cap as billing.
     * Null when no pricing applies.
     */
    public function reservationAmountFor(RestaurantOrder $order): ?int
    {
        $version = $this->pinnedVersion($order);
        if ($version === null) {
            $business = Business::withoutGlobalScopes()->find($order->business_id);
            $version = $business ? $this->payg->previewFor($business, now()) : null;
        }

        if ($version === null) {
            return null;
        }
        if (! $this->walletBillable($order, $version)) {
            return null;
        }

        return $this->feeFor($order, $version);
    }

    /**
     * Pins the pricing version in force now and holds the order's fee. Returns the existing hold when there already is
     * one (nothing is re-priced), and null when there is nothing to hold or pin: no pricing, or a source that the pricing
     * does not bill. A zero fee still pins the version, so a trial order stays free.
     */
    public function reserveForOrder(RestaurantOrder $order): ?array
    {
        if ($existing = $this->wallet->existingHold((string) $order->business_id, WalletService::SOURCE_ORDER, (string) $order->id)) {
            return $existing;
        }
        // Only a prepaid restaurant's orders are charged to the wallet; a weekly-billed restaurant's orders go on its statement.
        $this->modes->assertPrepaid((string) $order->business_id, 'WALLET_NOT_PREPAID', 'This restaurant is billed by weekly statement, so its orders cannot hold wallet funds.');
        if (! in_array($order->status, self::OPEN_STATUSES, true)) {
            throw new CommercialAccountingException("WALLET_ORDER_NOT_OPEN: An order in status '{$order->status}' cannot hold funds.");
        }

        // The restaurant's version in force now; a global PAYG version built from older terms is brought up to date first.
        $business = Business::withoutGlobalScopes()->find($order->business_id);
        $version = $business ? $this->payg->versionForNewOrder($business, now()) : null;
        if (! $version || ! $this->walletBillable($order, $version)) {
            return null;
        }

        return $this->wallet->reserve(
            (string) $order->business_id, $this->feeFor($order, $version), WalletService::SOURCE_ORDER, (string) $order->id,
            $this->key($order, 'reserve'), (string) $version->id,
        );
    }

    /**
     * Re-prices an open order whose value changed (items, delivery fee or discount), with the SAME pinned version, and
     * resizes the hold to match. Returns null when the fee did not change. Growing the hold needs available funds; if
     * they are missing it is refused and the caller decides what to do with the change.
     */
    public function syncReservationForOrder(RestaurantOrder $order): ?array
    {
        $reservation = $this->reservationFor($order);
        if (! $reservation || $reservation->status !== WalletReservation::STATUS_ACTIVE) {
            throw new CommercialAccountingException('WALLET_RESERVATION_NOT_FOUND: There is no open hold to resize for this order.');
        }
        $version = $this->pinnedVersion($order);
        if (! $version) {
            throw new CommercialAccountingException('WALLET_PRICING_MISSING: The hold has no pinned pricing version.');
        }

        $fee = $this->feeFor($order->fresh('items') ?? $order, $version);
        if ($fee === (int) $reservation->amount_minor) {
            return null;
        }

        return $this->wallet->resize(
            (string) $order->business_id, WalletService::SOURCE_ORDER, (string) $order->id, $fee,
            $this->key($order, 'resize:r'.((int) $reservation->revision + 1).':'.$fee),
        );
    }

    /** Debits the fee that the billing entry charged, once the order is completed. Never more than the hold. */
    public function settleForOrder(RestaurantOrder $order, OrderBillingEntry $entry): array
    {
        $this->assertSameOrder($order, $entry);
        if ($order->status !== 'completed') {
            throw new CommercialAccountingException("WALLET_ORDER_NOT_COMPLETED: Only a completed order is charged (status '{$order->status}').");
        }
        if ($entry->billing_status !== OrderBillingEntry::STATUS_CHARGED) {
            throw new CommercialAccountingException('WALLET_ENTRY_NOT_CHARGED: The billing entry has not been charged.');
        }
        if (BusinessBillingStatementItem::withoutGlobalScopes()->where('order_billing_entry_id', $entry->id)->exists()) {
            throw new CommercialAccountingException('WALLET_ORDER_ON_STATEMENT: This order is already on a statement and cannot also be charged to the wallet.');
        }

        $reservation = $this->reservationFor($order);
        if ($reservation && $reservation->pricing_version_id !== null && (string) $entry->pricing_version_id !== (string) $reservation->pricing_version_id) {
            throw new CommercialAccountingException('WALLET_PRICING_MISMATCH: The billing entry was not priced with the version pinned when the order was accepted.');
        }

        return $this->wallet->settle((string) $order->business_id, WalletService::SOURCE_ORDER, (string) $order->id, (int) $entry->fee_amount_minor, $this->key($order, 'settle'));
    }

    /** Releases the hold of an order that was cancelled or rejected before completion. */
    public function releaseForOrder(RestaurantOrder $order): array
    {
        if (! in_array($order->status, self::NOT_FULFILLED_STATUSES, true)) {
            throw new CommercialAccountingException("WALLET_ORDER_NOT_CANCELLED: Funds are released only for a cancelled or rejected order (status '{$order->status}').");
        }

        return $this->wallet->release((string) $order->business_id, WalletService::SOURCE_ORDER, (string) $order->id, $this->key($order, 'release'));
    }

    /** Undoes the wallet debit of an order after the fact (refund or cancellation after completion). */
    public function reverseSettlement(RestaurantOrder $order, string $reason, ?string $actorType = null, ?string $actorId = null): array
    {
        $debit = WalletTransaction::withoutGlobalScopes()
            ->where('business_id', $order->business_id)->where('type', WalletTransaction::TYPE_DEBIT)
            ->where('source_type', WalletService::SOURCE_ORDER)->where('source_id', (string) $order->id)->first();
        if (! $debit) {
            throw new CommercialAccountingException('WALLET_TRANSACTION_NOT_FOUND: This order was never charged to the wallet.');
        }

        return $this->wallet->reverse((string) $order->business_id, (string) $debit->id, $reason, $this->key($order, 'reversal'), $actorType, $actorId);
    }

    /**
     * Only completed WhatsApp AI orders are charged to the wallet (QR and web ordering are free at launch), and only if the
     * restaurant's pricing bills that source. No pricing version, hand-set or not, can put QR or web on the wallet.
     */
    private function walletBillable(RestaurantOrder $order, BusinessBillingPricingVersion $version): bool
    {
        $source = $this->sources->normalize($order);

        return $source['billable']
            && in_array($source['source'], PaygPricingSettingsService::BILLABLE_SOURCES, true)
            && in_array($source['source'], $version->billable_sources ?? [], true);
    }

    private function feeFor(RestaurantOrder $order, BusinessBillingPricingVersion $version): int
    {
        $order->loadMissing('items');
        $calculation = $this->values->calculate($order, [
            'eligible_value_components' => $version->eligible_value_components,
            'discount_treatment' => $version->discount_treatment,
        ]);
        $fee = CommercialMoney::multiplyBasisPoints($calculation['eligible_value_minor'], (int) $version->rate_basis_points);
        if ($version->minimum_fee_minor !== null) {
            $fee = max($fee, (int) $version->minimum_fee_minor);
        }
        if ($version->maximum_fee_minor !== null) {
            $fee = min($fee, (int) $version->maximum_fee_minor);
        }

        return $fee;
    }

    /** The funds currently held for this order, or null when none are held (no hold, or it is already settled or released). */
    public function activeHold(RestaurantOrder $order): ?WalletReservation
    {
        $reservation = $this->reservationFor($order);

        return $reservation && $reservation->status === WalletReservation::STATUS_ACTIVE ? $reservation : null;
    }

    /** The state of the order's hold: active, settled, released, or null when it never had one. */
    public function holdStatus(RestaurantOrder $order): ?string
    {
        return $this->reservationFor($order)?->status;
    }

    /** Whether the wallet really holds a debit for this order (a reversed debit still counts: the order was charged, then refunded). */
    public function hasDebit(RestaurantOrder $order): bool
    {
        return WalletTransaction::withoutGlobalScopes()
            ->where('business_id', $order->business_id)->where('type', WalletTransaction::TYPE_DEBIT)
            ->where('source_type', WalletService::SOURCE_ORDER)->where('source_id', (string) $order->id)->exists();
    }

    /** Whether the order has any hold at all, whatever became of it (it is then on the wallet path for good). */
    public function hasHold(RestaurantOrder $order): bool
    {
        return $this->reservationFor($order) !== null;
    }

    private function reservationFor(RestaurantOrder $order): ?WalletReservation
    {
        return WalletReservation::withoutGlobalScopes()
            ->where('business_id', $order->business_id)->where('source_type', WalletService::SOURCE_ORDER)->where('source_id', (string) $order->id)
            ->first();
    }

    private function pinnedVersion(RestaurantOrder $order): ?BusinessBillingPricingVersion
    {
        $pin = $this->reservationFor($order)?->pricing_version_id;

        return $pin ? BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $order->business_id)->find($pin) : null;
    }

    private function assertSameOrder(RestaurantOrder $order, OrderBillingEntry $entry): void
    {
        if ((string) $entry->restaurant_order_id !== (string) $order->id || (string) $entry->business_id !== (string) $order->business_id) {
            throw new CommercialAccountingException('WALLET_CROSS_TENANT_REFERENCE: The billing entry does not belong to this order.');
        }
    }

    private function key(RestaurantOrder $order, string $step): string
    {
        return 'order:'.$order->id.':'.$step;
    }
}
