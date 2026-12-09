<?php

namespace App\Domain\CommercialBilling;

use App\Domain\Agent\BusinessIncidentService;
use App\Domain\CommercialBilling\Payg\PaygChannelPolicy;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Models\BusinessCommercialModel;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\WalletReservation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CommercialOrderBillingService
{
    public function __construct(
        private readonly CommercialOrderEligibilityService $eligibility,
        private readonly EligibleOrderValueCalculator $values,
        private readonly OrderFinancialReconciliationService $reconciliation,
        private readonly BillingModeService $modes,
        private readonly WalletOrderLifecycle $wallet,
        private readonly PaygChannelPolicy $channels,
        private readonly OrderCommercialModelResolver $orderModels,
    ) {}

    public function process(string $orderId): ?OrderBillingEntry
    {
        return DB::transaction(function () use ($orderId): ?OrderBillingEntry {
            $order = RestaurantOrder::withoutGlobalScopes()
                ->with('items')
                ->lockForUpdate()
                ->findOrFail($orderId);
            $existing = OrderBillingEntry::withoutGlobalScopes()
                ->where('business_id', $order->business_id)
                ->where('restaurant_order_id', $order->id)
                ->lockForUpdate()
                ->first();

            if ($existing && in_array($existing->billing_status, [OrderBillingEntry::STATUS_CHARGED, OrderBillingEntry::STATUS_EXCLUDED], true)) {
                // A charged fee of a prepaid order that was never taken from the wallet (an earlier failure) is completed here.
                return $this->settleWalletFee($order, $existing);
            }

            // The order's own model decides, never the restaurant's current one. An order whose model cannot be decided (ambiguous
            // records, unknown value) is never charged, settled or put on a statement: it waits for a person.
            $orderModel = $this->orderModels->modelFor($order);
            if ($orderModel === null) {
                return $existing;
            }
            if ($orderModel === BusinessCommercialModel::MODEL_MONTHLY) {
                return $this->recordSubscriptionOrder($order, $existing);
            }

            $result = $this->eligibility->evaluate($order);
            $source = $result['source'];
            $pricing = $result['pricing'];
            $orderValueMinor = CommercialMoney::toMinor($order->getRawOriginal('total') ?? '0');
            $entryData = [
                'business_id' => $order->business_id,
                'restaurant_order_id' => $order->id,
                'order_number_snapshot' => $order->order_number,
                'source_snapshot' => $source['source'],
                'pricing_version_id' => $pricing?->id,
                'order_value_minor' => $orderValueMinor,
                'eligible_value_minor' => 0,
                'billing_model_snapshot' => $pricing?->billing_model,
                'rate_snapshot_basis_points' => $pricing?->rate_basis_points,
                'fee_amount_minor' => 0,
                'currency' => strtoupper((string) ($pricing?->currency ?: $order->business?->currency ?: 'PKR')),
                'billing_status' => OrderBillingEntry::STATUS_EXCLUDED,
                'exclusion_reason' => null,
                'calculation_breakdown' => [
                    'original_source' => $source['original'],
                    'eligibility_reason' => $result['reason'],
                ],
                'calculated_at' => null,
                'finalized_at' => null,
            ];

            if ($result['reason'] === 'missing_pricing') {
                $entryData['billing_status'] = OrderBillingEntry::STATUS_PENDING;
                $entryData['exclusion_reason'] = 'missing_pricing';
            } elseif ($result['eligible']) {
                $reconciliation = $this->reconciliation->reconcile($order);
                if (! $reconciliation['consistent']) {
                    $entryData['billing_status'] = OrderBillingEntry::STATUS_PENDING;
                    $entryData['exclusion_reason'] = 'data_inconsistent';
                    $entryData['calculation_breakdown'] = array_merge($entryData['calculation_breakdown'], [
                        'review_reason' => $reconciliation['reason'],
                        'reconciliation' => $reconciliation['breakdown'],
                    ]);

                    if ($existing) {
                        $existing->fill($entryData)->save();

                        return $existing->refresh();
                    }

                    return OrderBillingEntry::create($entryData);
                }
                $calculation = $this->values->calculate($order, [
                    'eligible_value_components' => $pricing->eligible_value_components,
                    'discount_treatment' => $pricing->discount_treatment,
                ]);
                $fee = CommercialMoney::multiplyBasisPoints($calculation['eligible_value_minor'], (int) $pricing->rate_basis_points);
                if ($pricing->minimum_fee_minor !== null) {
                    $fee = max($fee, (int) $pricing->minimum_fee_minor);
                }
                if ($pricing->maximum_fee_minor !== null) {
                    $fee = min($fee, (int) $pricing->maximum_fee_minor);
                }
                $entryData['order_value_minor'] = $calculation['order_value_minor'];
                $entryData['eligible_value_minor'] = $calculation['eligible_value_minor'];
                $entryData['fee_amount_minor'] = $fee;
                $entryData['billing_status'] = OrderBillingEntry::STATUS_CHARGED;
                $entryData['calculation_breakdown'] = array_merge($entryData['calculation_breakdown'], $calculation['breakdown'], [
                    'rate_basis_points' => (int) $pricing->rate_basis_points,
                    'fee_amount_minor' => $fee,
                    'rounding' => 'round_half_up_minor_unit',
                    'minimum_fee_minor' => $pricing->minimum_fee_minor,
                    'maximum_fee_minor' => $pricing->maximum_fee_minor,
                ]);
                $entryData['calculated_at'] = now();
                $entryData['finalized_at'] = now();

                if ($orderModel === BusinessCommercialModel::MODEL_PAYG) {
                    $hasHold = $this->wallet->hasHold($order);
                    if (! $hasHold && (($source['source'] ?? null) !== CommercialSourceNormalizer::WHATSAPP_AI || ! $this->channels->chargedWhenAccepted($order))) {
                        // An order that never held wallet funds was not charged when it was accepted: its channel was free then (web and
                        // dine-in are held at acceptance only when the SuperAdmin charges them; manual orders never are). It is never
                        // taken from the wallet and never put on a statement, and switching a channel on later does not charge it.
                        $entryData['billing_status'] = OrderBillingEntry::STATUS_EXCLUDED;
                        $entryData['fee_amount_minor'] = 0;
                        $entryData['exclusion_reason'] = 'prepaid_source_free';
                    } elseif (! $this->wallet->activeHold($order)) {
                        // A prepaid WhatsApp AI order whose commission was never held (or whose hold is already closed) must not quietly
                        // become free: it waits for review.
                        $hadHold = $hasHold;
                        $entryData['billing_status'] = OrderBillingEntry::STATUS_PENDING;
                        $entryData['fee_amount_minor'] = 0;
                        $entryData['exclusion_reason'] = $hadHold ? 'wallet_hold_closed' : 'wallet_hold_missing';
                        $entryData['finalized_at'] = null;
                        $this->reportUncollected($order, $hadHold ? 'The wallet hold of this completed order is already closed, so its commission is waiting for review.' : 'No funds were held for this completed order, so its commission is waiting for review.');
                    }
                }
            } else {
                $entryData['exclusion_reason'] = $result['reason'];
                $entryData['finalized_at'] = now();
            }

            if ($existing) {
                $existing->fill($entryData)->save();

                return $this->settleWalletFee($order, $existing->refresh());
            }

            try {
                return $this->settleWalletFee($order, OrderBillingEntry::create($entryData));
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                return OrderBillingEntry::withoutGlobalScopes()
                    ->where('business_id', $order->business_id)
                    ->where('restaurant_order_id', $order->id)
                    ->firstOrFail();
            }
        });
    }

    /** A monthly-subscription order incurs no commission: recorded as excluded, never held, charged or put on a statement. */
    private function recordSubscriptionOrder(RestaurantOrder $order, ?OrderBillingEntry $existing): OrderBillingEntry
    {
        if ($existing) {
            return $existing;
        }
        try {
            return OrderBillingEntry::create([
                'business_id' => $order->business_id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number,
                'source_snapshot' => (string) $order->source, 'order_value_minor' => CommercialMoney::toMinor($order->getRawOriginal('total') ?? '0'),
                'eligible_value_minor' => 0, 'fee_amount_minor' => 0, 'currency' => strtoupper((string) ($order->business?->currency ?: 'PKR')),
                'billing_status' => OrderBillingEntry::STATUS_EXCLUDED, 'exclusion_reason' => 'subscription_billing',
                'calculation_breakdown' => ['commercial_model' => BusinessCommercialModel::MODEL_MONTHLY], 'finalized_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            return OrderBillingEntry::withoutGlobalScopes()->where('business_id', $order->business_id)->where('restaurant_order_id', $order->id)->firstOrFail();
        }
    }

    /**
     * For a prepaid WhatsApp AI order, takes the charged fee from the wallet in the SAME database transaction as the fee record, so
     * a fee record that says "charged" always has its debit. The hold is first brought up to the order's current value (a no-op
     * unless the order changed after it was accepted); a failure undoes the fee record too and is retried, never left half done.
     */
    private function settleWalletFee(RestaurantOrder $order, OrderBillingEntry $entry): OrderBillingEntry
    {
        if ($entry->billing_status !== OrderBillingEntry::STATUS_CHARGED || ! $this->orderModels->isPayg($order)) {
            return $entry;
        }

        $status = $this->wallet->holdStatus($order);
        if ($status === null) {
            $this->reportUncollected($order, 'A charged fee has no wallet hold to collect it from.');

            return $entry;
        }
        if ($status === WalletReservation::STATUS_SETTLED) {
            // Collected already, but only if the wallet really holds the debit. A hold marked settled without one is a broken record.
            if (! $this->wallet->hasDebit($order)) {
                throw new CommercialAccountingException('WALLET_SETTLED_WITHOUT_DEBIT: The wallet hold of this order is marked settled but no debit exists. It needs review.');
            }

            return $entry;
        }
        if ($status === WalletReservation::STATUS_RELEASED) {
            // A released hold gave the funds back: the fee was not collected, so a charged record is not backed by a debit.
            throw new CommercialAccountingException('WALLET_HOLD_RELEASED: The wallet hold of this order was released, so its fee cannot be recorded as charged.');
        }

        $this->wallet->syncReservationForOrder($order);
        $this->wallet->settleForOrder($order, $entry);

        return $entry;
    }

    private function reportUncollected(RestaurantOrder $order, string $detail): void
    {
        Log::critical('Prepaid order commission could not be collected from the wallet.', ['business_id' => $order->business_id, 'order_id' => $order->id, 'detail' => $detail]);
        app(BusinessIncidentService::class)->record((string) $order->business_id, BusinessIncidentService::KIND_WALLET_SETTLEMENT, "Order {$order->order_number}: {$detail}", $order->conversation_id ? (string) $order->conversation_id : null);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
