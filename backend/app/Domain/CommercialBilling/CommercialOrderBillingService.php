<?php

namespace App\Domain\CommercialBilling;

use App\Domain\Agent\BusinessIncidentService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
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

                if ($this->modes->isPrepaid((string) $order->business_id)) {
                    if (($source['source'] ?? null) !== CommercialSourceNormalizer::WHATSAPP_AI) {
                        // QR, web and manual orders are free under PAYG at launch: never taken from the wallet, never put on a statement.
                        $entryData['billing_status'] = OrderBillingEntry::STATUS_EXCLUDED;
                        $entryData['fee_amount_minor'] = 0;
                        $entryData['exclusion_reason'] = 'prepaid_source_free';
                    } elseif (! $this->wallet->activeHold($order)) {
                        // A prepaid WhatsApp AI order whose commission was never held must not quietly become free: it waits for review.
                        $entryData['billing_status'] = OrderBillingEntry::STATUS_PENDING;
                        $entryData['fee_amount_minor'] = 0;
                        $entryData['exclusion_reason'] = 'wallet_hold_missing';
                        $entryData['finalized_at'] = null;
                        $this->reportUncollected($order, 'No funds were held for this completed order, so its commission is waiting for review.');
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

    /**
     * For a prepaid WhatsApp AI order, takes the charged fee from the wallet in the SAME database transaction as the fee record, so
     * a fee record that says "charged" always has its debit. The hold is first brought up to the order's current value (a no-op
     * unless the order changed after it was accepted); a failure undoes the fee record too and is retried, never left half done.
     */
    private function settleWalletFee(RestaurantOrder $order, OrderBillingEntry $entry): OrderBillingEntry
    {
        if ($entry->billing_status !== OrderBillingEntry::STATUS_CHARGED || ! $this->modes->isPrepaid((string) $order->business_id)) {
            return $entry;
        }

        $reservation = $this->wallet->hasHold($order);
        if (! $reservation) {
            $this->reportUncollected($order, 'A charged fee has no wallet hold to collect it from.');

            return $entry;
        }
        if ($this->wallet->activeHold($order) === null) {
            return $entry; // already settled (or released): nothing more to take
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
