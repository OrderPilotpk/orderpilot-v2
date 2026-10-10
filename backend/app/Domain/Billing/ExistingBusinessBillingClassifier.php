<?php

namespace App\Domain\Billing;

use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialBillingAccountControl;
use App\Models\CommercialPayment;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\Subscription;
use Carbon\Carbon;
use Carbon\CarbonInterface;

final class ExistingBusinessBillingClassifier
{
    public const SAFE_PPO = 'SAFE_PPO';

    public const SAFE_MONTHLY = 'SAFE_MONTHLY';

    public const AMBIGUOUS = 'AMBIGUOUS';

    public const UNCLASSIFIED = 'UNCLASSIFIED';

    /**
     * @return array{
     *     classification: self::SAFE_PPO|self::SAFE_MONTHLY|self::AMBIGUOUS|self::UNCLASSIFIED,
     *     evidence: array<int, string>,
     *     conflicts: array<int, string>,
     *     reasons: array<int, string>,
     *     effective_from: ?CarbonInterface
     * }
     */
    public function classify(Business $business): array
    {
        $evidence = [];
        $conflicts = [];
        $reasons = [];

        if (BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->exists()) {
            return $this->result(self::UNCLASSIFIED, ['EXISTING_BILLING_CONTRACT'], [], ['EXISTING_BILLING_CONTRACT'], null);
        }

        $hasPricing = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->exists();
        $hasChargedEntry = OrderBillingEntry::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('billing_status', OrderBillingEntry::STATUS_CHARGED)
            ->exists();
        $hasFinalizedStatement = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->exists();
        $hasVerifiedPayment = CommercialPayment::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('status', CommercialPayment::STATUS_VERIFIED)
            ->exists();

        foreach ([
            [$hasPricing, 'COMMERCIAL_PRICING_EXISTS'],
            [$hasChargedEntry, 'CHARGED_COMMERCIAL_ENTRY_EXISTS'],
            [$hasFinalizedStatement, 'FINALIZED_COMMERCIAL_STATEMENT_EXISTS'],
            [$hasVerifiedPayment, 'VERIFIED_COMMERCIAL_PAYMENT_EXISTS'],
        ] as [$exists, $code]) {
            if ($exists) {
                $evidence[] = $code;
            }
        }

        if (CommercialBillingAccountControl::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('is_restricted', true)
            ->exists()) {
            // Restriction is supporting context only; a control row is not an authoritative ledger record.
            $evidence[] = 'COMMERCIAL_RESTRICTION_EXISTS';
        }

        $hasStrongPpoEvidence = $hasPricing || $hasChargedEntry || $hasFinalizedStatement || $hasVerifiedPayment;
        $subscriptions = Subscription::query()->where('business_id', $business->id)->get();
        $hasPaidMonthlyConflict = false;
        foreach ($subscriptions as $subscription) {
            if ($subscription->status === 'trialing' && (float) $subscription->amount === 0.0) {
                $evidence[] = 'ZERO_AMOUNT_TRIAL_SUBSCRIPTION';
            }

            if ((float) $subscription->amount > 0.0 && in_array($subscription->status, ['active', 'grace_period'], true)) {
                $hasPaidMonthlyConflict = true;
                $conflicts[] = 'PAID_MONTHLY_LOOKING_SUBSCRIPTION';
            }

            if (
                (float) $subscription->amount > 0.0
                && in_array($subscription->status, ['cancelled', 'expired', 'suspended'], true)
                && in_array($subscription->billing_cycle, ['monthly', 'yearly'], true)
                && $subscription->starts_at !== null
                && $subscription->current_period_ends_at !== null
            ) {
                $hasPaidMonthlyConflict = true;
                $conflicts[] = 'HISTORICAL_MONTHLY_TERM_CONFLICT';
            }
        }

        if ($hasPaidMonthlyConflict) {
            return $this->result(self::AMBIGUOUS, array_values(array_unique($evidence)), array_values(array_unique($conflicts)), ['MONTHLY_LOOKING_LEGACY_STATE'], null);
        }

        if (! $hasStrongPpoEvidence) {
            if (OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business->id)->where('billing_status', OrderBillingEntry::STATUS_PENDING)->exists()) {
                $evidence[] = 'PENDING_COMMERCIAL_ENTRY_ONLY';
            }
            if (OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business->id)->where('billing_status', OrderBillingEntry::STATUS_EXCLUDED)->exists()) {
                $evidence[] = 'EXCLUDED_COMMERCIAL_ENTRY_ONLY';
            }

            return $this->result(self::UNCLASSIFIED, array_values(array_unique($evidence)), [], ['NO_STRONG_PPO_EVIDENCE'], null);
        }

        $effectiveFrom = $this->safeEffectiveFrom($business);
        if ($effectiveFrom === null) {
            return $this->result(self::AMBIGUOUS, array_values(array_unique($evidence)), ['TIMELINE_CONFLICT'], ['TIMELINE_CONFLICT'], null);
        }

        return $this->result(self::SAFE_PPO, array_values(array_unique($evidence)), [], ['AUTHORITATIVE_COMMERCIAL_HISTORY'], $effectiveFrom);
    }

    private function safeEffectiveFrom(Business $business): ?CarbonInterface
    {
        if (! $business->created_at instanceof CarbonInterface) {
            return null;
        }

        $candidates = [$business->created_at];
        $timestamps = [
            RestaurantOrder::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->whereNotNull('completed_at')
                ->min('completed_at'),
            OrderBillingEntry::withoutGlobalScopes()
                ->join('restaurant_orders', 'restaurant_orders.id', '=', 'order_billing_entries.restaurant_order_id')
                ->where('order_billing_entries.business_id', $business->id)
                ->where('restaurant_orders.business_id', $business->id)
                ->whereNotNull('restaurant_orders.completed_at')
                ->min('restaurant_orders.completed_at'),
            BusinessBillingPricingVersion::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->min('effective_from'),
            BusinessBillingStatement::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                ->min('period_start'),
        ];

        foreach ($timestamps as $timestamp) {
            if ($timestamp === null) {
                continue;
            }

            try {
                $candidate = Carbon::parse((string) $timestamp);
            } catch (\Throwable) {
                return null;
            }

            // Permit one second for database precision differences, but not materially impossible history.
            if ($candidate->lessThan($business->created_at->copy()->subSecond())) {
                return null;
            }
            $candidates[] = $candidate;
        }

        return collect($candidates)->sortBy(fn (CarbonInterface $candidate): int => $candidate->getTimestamp())->first();
    }

    /**
     * @param array<int, string> $evidence
     * @param array<int, string> $conflicts
     * @param array<int, string> $reasons
     * @return array{classification: self::SAFE_PPO|self::SAFE_MONTHLY|self::AMBIGUOUS|self::UNCLASSIFIED, evidence: array<int, string>, conflicts: array<int, string>, reasons: array<int, string>, effective_from: ?CarbonInterface}
     */
    private function result(string $classification, array $evidence, array $conflicts, array $reasons, ?CarbonInterface $effectiveFrom): array
    {
        return compact('classification', 'evidence', 'conflicts', 'reasons') + [
            'effective_from' => $effectiveFrom,
        ];
    }
}
