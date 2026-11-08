<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialMoney;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\EligibleOrderValueCalculator;
use App\Models\BusinessBillingStatementItem;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\WalletTransaction;

/**
 * Maps a restaurant order's real lifecycle onto the wallet, using the order's own pricing version (never a fixed rate):
 *
 *   accepted and still open      -> reserveForOrder      holds the fee that the order will cost
 *   completed and charged        -> settleForOrder       debits the fee the billing entry actually charged
 *   cancelled or rejected (open) -> releaseForOrder      gives the held funds back
 *   refunded or cancelled later  -> reverseSettlement    undoes the debit, with a reason
 *
 * It is not called from order creation or completion yet; a later phase wires it in. It never touches weekly statements,
 * but refuses to charge an order that a statement already carries, so one order is never billed twice.
 */
final class WalletOrderLifecycle
{
    private const OPEN_STATUSES = ['new', 'pending', 'confirmed', 'preparing', 'ready'];

    private const NOT_FULFILLED_STATUSES = ['cancelled', 'rejected'];

    public function __construct(
        private readonly WalletService $wallet,
        private readonly CommercialPricingVersionService $pricing,
        private readonly EligibleOrderValueCalculator $values,
    ) {}

    /**
     * The fee this order will cost under the pricing version in force when it was placed: the same percentage, floor
     * and cap the billing service applies at completion. Null when no pricing is in force.
     */
    public function reservationAmountFor(RestaurantOrder $order): ?int
    {
        $version = $this->pricing->resolve((string) $order->business_id, $order->placed_at ?? $order->created_at ?? now());
        if (! $version) {
            return null;
        }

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

    /** Holds the order's fee. Returns null when there is nothing to hold (no pricing, or a zero fee such as during the trial). */
    public function reserveForOrder(RestaurantOrder $order): ?array
    {
        if (! in_array($order->status, self::OPEN_STATUSES, true)) {
            throw new CommercialAccountingException("WALLET_ORDER_NOT_OPEN: An order in status '{$order->status}' cannot hold funds.");
        }

        $amount = $this->reservationAmountFor($order);
        if ($amount === null || $amount <= 0) {
            return null;
        }

        return $this->wallet->reserve((string) $order->business_id, $amount, WalletService::SOURCE_ORDER, (string) $order->id, $this->key($order, 'reserve'));
    }

    /** Debits the fee that the billing entry charged, once the order is completed. */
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
