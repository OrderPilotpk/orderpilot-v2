<?php

namespace App\Domain\CommercialBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class CommercialOrderBillingService
{
    public function __construct(
        private readonly BillingContractResolver $contracts,
        private readonly CommercialOrderEligibilityService $eligibility,
        private readonly EligibleOrderValueCalculator $values,
        private readonly OrderFinancialReconciliationService $reconciliation,
    ) {}

    public function process(string $orderId): ?OrderBillingEntry
    {
        return DB::transaction(function () use ($orderId): ?OrderBillingEntry {
            // Serialize billing workers with completion and statement closure. Always take
            // the tenant barrier before touching the order or its billing entry.
            $barrier = app(CommercialFinancialBarrier::class);
            $barrier->assertReadCommitted();
            $businessId = (string) RestaurantOrder::withoutGlobalScopes()->whereKey($orderId)->value('business_id');
            if ($businessId === '') {
                throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(RestaurantOrder::class, [$orderId]);
            }
            $barrier->lockBusiness($businessId);

            $order = RestaurantOrder::withoutGlobalScopes()
                ->with('items')
                ->lockForUpdate()
                ->findOrFail($orderId);
            if ((string) $order->business_id !== $businessId) {
                throw new \LogicException('COMMERCIAL_ORDER_BUSINESS_CHANGED: Order business changed while acquiring the billing barrier.');
            }
            $existing = OrderBillingEntry::withoutGlobalScopes()
                ->where('business_id', $order->business_id)
                ->where('restaurant_order_id', $order->id)
                ->lockForUpdate()
                ->first();

            if ($existing && in_array($existing->billing_status, [OrderBillingEntry::STATUS_CHARGED, OrderBillingEntry::STATUS_EXCLUDED], true)) {
                return $existing;
            }

            // Existing historical entries are preserved. New or recoverable processing is only
            // permitted when the contract covering the financial event is PPO.
            if ($order->completed_at === null) {
                return $existing;
            }

            if ($order->completed_at !== null) {
                $contract = $this->contracts->resolveForBusinessAt($order->business_id, $order->completed_at);
                if ($contract?->billing_model !== BusinessBillingContract::MODEL_PAY_PER_ORDER) {
                    return $existing;
                }

                if (BusinessBillingStatement::withoutGlobalScopes()
                    ->where('business_id', $order->business_id)
                    ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                    ->where('period_start', '<=', $order->completed_at)
                    ->where('period_end', '>', $order->completed_at)
                    ->exists()) {
                    throw new CommercialAccountingException('COMMERCIAL_ORDER_PERIOD_ALREADY_CLOSED: A missing or unresolved PPO fee cannot be added after its statement period has been finalized.');
                }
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
            } else {
                $entryData['exclusion_reason'] = $result['reason'];
                $entryData['finalized_at'] = now();
            }

            if ($existing) {
                $existing->fill($entryData)->save();

                return $existing->refresh();
            }

            try {
                return OrderBillingEntry::create($entryData);
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                return OrderBillingEntry::withoutGlobalScopes()
                    ->where('business_id', $order->business_id)
                    ->where('restaurant_order_id', $order->id)
                    ->firstOrFail();
            }
        }, 3);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
