<?php

namespace App\Domain\AI\Accounting;

use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\BusinessAiBillingEvent;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use Carbon\CarbonInterface;

class BusinessAiBillingAccountService
{
    public const DEFAULT_THRESHOLDS = [50, 80, 90, 95, 100];

    public function __construct(private readonly BillingCycleResolver $cycles) {}

    /** @return array<string, mixed> */
    public function snapshot(string $businessId, ?CarbonInterface $at = null): array
    {
        $setting = BusinessAiBillingSetting::query()->where('business_id', $businessId)->first();
        $billingType = $setting?->billing_type ?: BusinessAiBillingSetting::BILLING_TYPE_POSTPAID;
        $cycle = $billingType === BusinessAiBillingSetting::BILLING_TYPE_POSTPAID
            ? $this->cycles->current($setting?->billing_cycle_anchor, $at)
            : ['start' => null, 'end' => null];

        $this->releaseExpired($businessId, $at);
        $allocatedMinor = (int) BusinessAiBudgetEntry::query()
            ->where('business_id', $businessId)
            ->where('currency', $setting?->currency ?: 'PKR')
            ->sum('amount_minor');
        $allocated = bcdiv((string) $allocatedMinor, '100', DecimalMath::SCALE);
        $query = AiProviderCall::query()
            ->where('business_id', $businessId)
            ->where('provider_mode', 'managed')
            ->where(function ($query) {
                $query->whereNull('metering_state')->orWhere('metering_state', AiProviderCall::METERING_STATE_FINALIZED);
            })
            ->where('financial_status', 'calculated')
            ->whereNotNull('billable_ai_total_pkr');
        if ($cycle['start'] !== null) {
            $query->where('started_at', '>=', $cycle['start'])->where('started_at', '<', $cycle['end']);
        }
        // One SUM in the database. Loading every call of the business into PHP made each spend check slower as
        // the history grew, and it ran inside the spend lock, so one slow check held up the others.
        $consumed = $this->sumDecimal($query, 'billable_ai_total_pkr');
        $remaining = DecimalMath::subtract($allocated, $consumed);
        $limit = $setting?->postpaid_spend_limit_minor === null
            ? null
            : bcdiv((string) $setting->postpaid_spend_limit_minor, '100', DecimalMath::SCALE);
        $accrued = $billingType === BusinessAiBillingSetting::BILLING_TYPE_POSTPAID ? $consumed : '0.000000000000';
        $remainingLimit = $limit === null ? null : DecimalMath::subtract($limit, $accrued);
        $active = $this->sumDecimal(
            AiSpendReservation::query()->where('business_id', $businessId)->where('status', AiSpendReservation::STATUS_ACTIVE),
            'reserved_amount_pkr'
        );
        $available = $billingType === BusinessAiBillingSetting::BILLING_TYPE_PREPAID
            ? DecimalMath::subtract($remaining, $active)
            : ($remainingLimit === null ? null : DecimalMath::subtract($remainingLimit, $active));

        return [
            'business_id' => $businessId,
            'billing_type' => $billingType,
            'currency' => $setting?->currency ?: 'PKR',
            'allocated_budget' => $allocated,
            'consumed' => $consumed,
            'remaining_balance' => $remaining,
            'current_accrued_charges' => $accrued,
            'spend_limit' => $limit,
            'remaining_spend_limit' => $remainingLimit,
            'active_reservations' => $active,
            'available_to_authorize' => $available,
            'hard_stop_enabled' => (bool) ($setting?->hard_stop_enabled ?? false),
            'billing_cycle_start' => $cycle['start']?->toISOString(),
            'billing_cycle_end' => $cycle['end']?->toISOString(),
            'alert_thresholds' => $this->thresholds($setting?->alert_thresholds),
        ];
    }

    public function syncThresholdEvents(array $snapshot): void
    {
        $limit = $snapshot['billing_type'] === BusinessAiBillingSetting::BILLING_TYPE_PREPAID
            ? $snapshot['allocated_budget'] : $snapshot['spend_limit'];
        if ($limit === null) {
            return;
        }
        $consumed = $snapshot['billing_type'] === BusinessAiBillingSetting::BILLING_TYPE_PREPAID
            ? $snapshot['consumed'] : $snapshot['current_accrued_charges'];
        $percent = bccomp($limit, '0', DecimalMath::SCALE) <= 0
            ? (bccomp($consumed, '0', DecimalMath::SCALE) > 0 ? '100.000' : '0.000')
            : bcdiv(bcmul($consumed, '100', 24), $limit, 3);
        foreach ($snapshot['alert_thresholds'] as $threshold) {
            $threshold = bcadd((string) $threshold, '0', 3);
            if (bccomp($percent, $threshold, 3) < 0) {
                continue;
            }
            $period = $snapshot['billing_type'] === BusinessAiBillingSetting::BILLING_TYPE_POSTPAID
                ? ($snapshot['billing_cycle_start'] ?: 'unbounded') : 'lifetime';
            $key = implode(':', ['ai-usage', $snapshot['business_id'], $snapshot['billing_type'], $period, $threshold]);
            BusinessAiBillingEvent::query()->firstOrCreate(
                ['idempotency_key' => $key],
                [
                    'business_id' => $snapshot['business_id'], 'event_type' => 'usage_threshold_reached',
                    'threshold_percent' => $threshold, 'billing_type' => $snapshot['billing_type'],
                    'period_start' => $snapshot['billing_cycle_start'], 'period_end' => $snapshot['billing_cycle_end'],
                    'snapshot' => $snapshot,
                ]
            );
        }
    }

    public function releaseExpired(string $businessId, ?CarbonInterface $at = null): int
    {
        return AiSpendReservation::query()->where('business_id', $businessId)->where('status', AiSpendReservation::STATUS_ACTIVE)
            ->whereNotNull('expires_at')->where('expires_at', '<=', $at ?: now())
            ->whereDoesntHave('providerCalls', fn ($query) => $query->whereIn('metering_state', [AiProviderCall::METERING_STATE_PREPARED, AiProviderCall::METERING_STATE_INCOMPLETE]))
            ->update(['status' => AiSpendReservation::STATUS_EXPIRED, 'released_at' => now()]);
    }

    /**
     * SUM of a money column as a 12 decimal string. PostgreSQL returns the exact numeric as a string; SQLite (tests)
     * returns a float, which is formatted without scientific notation.
     */
    private function sumDecimal($query, string $column): string
    {
        $total = $query->sum($column);
        if ($total === null || $total === '') {
            return '0.000000000000';
        }

        return DecimalMath::normalize(is_float($total) ? number_format($total, DecimalMath::SCALE, '.', '') : (string) $total);
    }

    /** @return array<int, int> */
    private function thresholds(?array $configured): array
    {
        $values = $configured ?: self::DEFAULT_THRESHOLDS;
        $values = array_map(static fn ($value) => (int) $value, array_keys($configured ?: []) === range(0, count($values) - 1) ? $values : array_keys($values));

        return array_values(array_unique(array_filter($values, static fn (int $value) => $value >= 0 && $value <= 100)));
    }
}
