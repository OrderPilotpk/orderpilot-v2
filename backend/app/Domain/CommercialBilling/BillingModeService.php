<?php

namespace App\Domain\CommercialBilling;

use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialPayment;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The one answer to "how does this restaurant pay OrderPilot?"
 *
 *  - prepaid_payg   : a row exists in business_billing_modes. Fees are paid from the prepaid wallet. No weekly statement is
 *                     ever generated, no statement payment is accepted, and no wallet fee ever becomes a postpaid debt.
 *  - legacy_weekly  : no row. The original weekly billing keeps working unchanged for the restaurant's history and
 *                     collection. The wallet is closed to it, so one order can never be charged twice.
 *
 * Every new restaurant is prepaid (assigned when it is approved). An existing restaurant stays legacy until a SuperAdmin
 * switches it, and only when it owes nothing and nothing is waiting to be billed: nothing is written off or converted.
 */
final class BillingModeService
{
    /** Move the restaurant onto the SuperAdmin's current PAYG terms (the usual choice). */
    public const PRICING_PAYG_TERMS = 'payg_terms';

    /** Keep the restaurant's current percentage and fee bounds as its own PAYG agreement (QR/web still free). */
    public const PRICING_KEEP_CURRENT = 'keep_current';

    /** Whether new restaurants may become prepaid at all (the rollout switch; off by default). */
    public function prepaidEnabled(): bool
    {
        return (bool) config('commercial_billing.prepaid_enabled', false);
    }

    /**
     * THE one answer to "which commercial model is this restaurant on?" (payg | monthly_subscription | legacy_weekly).
     *
     * Without a date it is the model in force now and behaves exactly as the old isPrepaid() did: the latest history row decides,
     * else a business_billing_modes prepaid row means payg (its effective_from is ignored), else legacy weekly. With a date it is the
     * model that was in force at that instant (a prepaid row only counts from its effective_from). A history row holding an
     * unknown value throws CommercialModelUnresolvableException: bad data never silently becomes a model that charges money.
     */
    public function modelFor(string $businessId, ?CarbonInterface $at = null): string
    {
        $cut = $at ?? now();
        $row = BusinessCommercialModel::query()->where('business_id', $businessId)->where('effective_from', '<=', $cut)->orderByDesc('sequence')->first();
        if ($row !== null) {
            if (! in_array($row->model, BusinessCommercialModel::MODELS, true)) {
                throw new CommercialModelUnresolvableException('COMMERCIAL_MODEL_UNRESOLVABLE: The commercial model history of this restaurant holds an unknown value.');
            }

            return $row->model;
        }

        $prepaid = BusinessBillingMode::query()->where('business_id', $businessId)->where('mode', BusinessBillingMode::MODE_PREPAID);
        if ($at !== null) {
            $prepaid->where('effective_from', '<=', $at);
        }

        return $prepaid->exists() ? BusinessCommercialModel::MODEL_PAYG : BusinessCommercialModel::MODEL_LEGACY_WEEKLY;
    }

    /** modelFor() that answers null instead of throwing when the data is unusable; the failure is logged. Never a charging model. */
    public function modelOrNull(string $businessId, ?CarbonInterface $at = null): ?string
    {
        if ($at === null) {
            return \App\Domain\CommercialBilling\Entitlements\EntitlementSnapshot::remember('model:'.$businessId, fn () => $this->resolveModelOrNull($businessId, null));
        }

        return $this->resolveModelOrNull($businessId, $at);
    }

    private function resolveModelOrNull(string $businessId, ?CarbonInterface $at): ?string
    {
        try {
            return $this->modelFor($businessId, $at);
        } catch (CommercialModelUnresolvableException $exception) {
            Log::critical('Commercial model could not be resolved; no billing treatment is applied.', ['business_id' => $businessId, 'detail' => $exception->getMessage()]);

            return null;
        }
    }

    public function isPrepaid(string $businessId): bool
    {
        return $this->modelOrNull($businessId) === BusinessCommercialModel::MODEL_PAYG;
    }

    public function isMonthly(string $businessId): bool
    {
        return $this->modelOrNull($businessId) === BusinessCommercialModel::MODEL_MONTHLY;
    }

    public function isLegacyWeekly(string $businessId): bool
    {
        return $this->modelOrNull($businessId) === BusinessCommercialModel::MODEL_LEGACY_WEEKLY;
    }

    /**
     * The legacy label of the model (prepaid_payg | legacy_weekly) kept for existing callers, plus monthly_subscription.
     * Throws when the model cannot be resolved.
     */
    public function modeFor(string $businessId): string
    {
        return match ($this->modelFor($businessId)) {
            BusinessCommercialModel::MODEL_PAYG => BusinessBillingMode::MODE_PREPAID,
            BusinessCommercialModel::MODEL_MONTHLY => BusinessCommercialModel::MODEL_MONTHLY,
            default => BusinessBillingMode::MODE_LEGACY,
        };
    }

    /** The label of a model for screens and APIs; an unresolvable model is shown as such, never as a billing model. */
    public function modeLabel(?string $model): string
    {
        return match ($model) {
            BusinessCommercialModel::MODEL_PAYG => BusinessBillingMode::MODE_PREPAID,
            BusinessCommercialModel::MODEL_LEGACY_WEEKLY => BusinessBillingMode::MODE_LEGACY,
            null => 'unresolved',
            default => $model,
        };
    }

    /** Throws unless the restaurant is on the weekly model: used by every legacy weekly-billing write path. */
    public function assertLegacyBilling(string $businessId, string $code, string $message): void
    {
        if (! $this->isLegacyWeekly($businessId)) {
            throw new CommercialAccountingException($code.': '.$message);
        }
    }

    /** Throws unless the restaurant is prepaid: used by every wallet path. */
    public function assertPrepaid(string $businessId, string $code, string $message): void
    {
        if (! $this->isPrepaid($businessId)) {
            throw new CommercialAccountingException($code.': '.$message);
        }
    }

    /**
     * Whether a restaurant being approved is a genuinely new account that should become prepaid: the rollout is on, it is
     * not prepaid yet and it has no billing history (a price, a statement, a fee record or a payment). Ask this BEFORE its
     * pricing is created, because the new pricing itself counts as history.
     */
    public function isEligibleAsNewBusiness(Business $business): bool
    {
        return $this->prepaidEnabled() && $this->isLegacyWeekly((string) $business->id) && ! $this->hasBillingHistory((string) $business->id);
    }

    /** Records a new restaurant as prepaid. Idempotent. The caller has already decided it is eligible. */
    public function markNewBusinessPrepaid(Business $business, ?string $actorId = null, ?CarbonInterface $effectiveFrom = null): ?BusinessBillingMode
    {
        try {
            return DB::transaction(fn () => BusinessBillingMode::query()->create([
                'business_id' => $business->id, 'mode' => BusinessBillingMode::MODE_PREPAID, 'source' => BusinessBillingMode::SOURCE_NEW,
                'effective_from' => $effectiveFrom ?? now(), 'set_by_id' => $actorId, 'reason' => 'New restaurant: prepaid pay-as-you-go from approval',
            ]));
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            return null;
        }
    }

    /** Eligibility check and record in one call, for a restaurant with no pricing step (nothing to keep consistent). */
    public function assignToNewBusiness(Business $business, ?string $actorId = null): ?BusinessBillingMode
    {
        return $this->isEligibleAsNewBusiness($business) ? $this->markNewBusinessPrepaid($business, $actorId) : null;
    }

    /** Whether the restaurant has any billing-mode row (history of a past PAYG assignment), whatever its effective date. */
    public function hasModeRow(string $businessId): bool
    {
        return BusinessBillingMode::query()->where('business_id', $businessId)->exists();
    }

    public function hasBillingHistory(string $businessId): bool
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $businessId)->exists()
            || BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $businessId)->exists()
            || OrderBillingEntry::withoutGlobalScopes()->where('business_id', $businessId)->exists()
            || CommercialPayment::withoutGlobalScopes()->where('business_id', $businessId)->exists();
    }

    /**
     * What a legacy restaurant still owes or has waiting. A restaurant can move to prepaid only when every number is zero,
     * because moving it would otherwise strand or hide money: nothing here is ever cancelled or written off.
     *
     * @return array{eligible: bool, business_id: string, mode: string, blockers: array<string, int>, outstanding_minor: int, unbilled_fee_minor: int}
     */
    public function readiness(string $businessId): array
    {
        $statements = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $businessId);
        $outstanding = (clone $statements)->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)->where('outstanding_minor', '>', 0);
        $unbilled = OrderBillingEntry::withoutGlobalScopes()->where('business_id', $businessId)
            ->where('billing_status', OrderBillingEntry::STATUS_CHARGED)->whereDoesntHave('statementItem');

        $blockers = [
            'open_statements' => (clone $statements)->where('statement_status', '!=', BusinessBillingStatement::STATUS_FINALIZED)->count(),
            'finalized_statements_with_balance' => (clone $outstanding)->count(),
            'payment_claims_awaiting_verification' => CommercialPayment::withoutGlobalScopes()->where('business_id', $businessId)->where('status', CommercialPayment::STATUS_PENDING)->count(),
            'fees_not_yet_on_a_statement' => (clone $unbilled)->count(),
            'fee_records_needing_review' => OrderBillingEntry::withoutGlobalScopes()->where('business_id', $businessId)->where('billing_status', OrderBillingEntry::STATUS_PENDING)->count(),
            'future_dated_pricing' => BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $businessId)->where('effective_from', '>', now())->count(),
            'orders_in_progress' => RestaurantOrder::withoutGlobalScopes()->where('business_id', $businessId)->where('is_test', false)
                ->whereNotIn('status', ['completed', 'cancelled', 'rejected'])->count(),
            'adjustments_not_on_a_statement' => BillingAdjustment::withoutGlobalScopes()->where('business_id', $businessId)
                ->whereNull('business_billing_statement_id')->whereNull('reversal_of_id')
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('billing_adjustments as r')->whereColumn('r.reversal_of_id', 'billing_adjustments.id'))->count(),
            'completed_orders_without_a_fee_record' => RestaurantOrder::withoutGlobalScopes()->where('business_id', $businessId)->where('status', 'completed')->where('is_test', false)
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('order_billing_entries')->whereColumn('order_billing_entries.restaurant_order_id', 'restaurant_orders.id'))->count(),
        ];

        return [
            'eligible' => array_sum($blockers) === 0,
            'business_id' => $businessId,
            'mode' => $this->modeFor($businessId),
            'blockers' => $blockers,
            'outstanding_minor' => (int) (clone $outstanding)->sum('outstanding_minor'),
            'unbilled_fee_minor' => (int) (clone $unbilled)->sum('fee_amount_minor'),
        ];
    }

    /**
     * Moves an existing restaurant to prepaid billing, one way. Refused with the full list of what is still owed or pending
     * unless there is nothing: no statement open, nothing outstanding, no payment waiting, no fee waiting to be billed, no price
     * scheduled for later.
     *
     * The old pricing cannot say whether it is a plain weekly price or a special agreement, so the SuperAdmin must choose
     * (never guessed): move onto the current PAYG terms, or keep the restaurant's current percentage and fee bounds as its own
     * PAYG agreement. Either way the new pricing starts now for future orders; the old version is only closed, never edited, so
     * every earlier order, statement and payment keeps exactly what it had.
     */
    public function switchToPrepaid(string $businessId, string $actorId, string $reason, ?string $pricingChoice = null): BusinessBillingMode
    {
        if (! $this->prepaidEnabled()) {
            throw new CommercialAccountingException('COMMERCIAL_PREPAID_DISABLED: Prepaid billing is not switched on yet, so no restaurant can be moved to it.');
        }
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new CommercialAccountingException('COMMERCIAL_BILLING_MODE_FORBIDDEN: Only a SuperAdmin can change a restaurant\'s billing mode.');
        }
        if (trim($reason) === '') {
            throw new CommercialAccountingException('COMMERCIAL_BILLING_MODE_REASON_REQUIRED: A reason is required.');
        }
        if (! in_array($pricingChoice, [self::PRICING_PAYG_TERMS, self::PRICING_KEEP_CURRENT], true)) {
            throw new CommercialAccountingException('COMMERCIAL_BILLING_MODE_PRICING_CHOICE_REQUIRED: Choose how this restaurant is priced from now on: '.self::PRICING_PAYG_TERMS.' (the current PAYG terms) or '.self::PRICING_KEEP_CURRENT.' (keep its current percentage and fee bounds).');
        }

        return DB::transaction(function () use ($businessId, $actorId, $reason, $pricingChoice): BusinessBillingMode {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            if ($existing = BusinessBillingMode::query()->where('business_id', $businessId)->first()) {
                return $existing;
            }
            if ($this->modelFor($businessId) !== BusinessCommercialModel::MODEL_LEGACY_WEEKLY) {
                throw new CommercialAccountingException('COMMERCIAL_MODEL_UNSUPPORTED_SOURCE: Only a restaurant on weekly billing can be moved to prepaid.');
            }

            $readiness = $this->readiness($businessId);
            if (! $readiness['eligible']) {
                $open = collect($readiness['blockers'])->filter()->map(fn (int $count, string $name) => "{$name}={$count}")->implode(', ');
                throw new CommercialAccountingException("COMMERCIAL_BILLING_MODE_NOT_READY: This restaurant still has open weekly billing ({$open}; outstanding {$readiness['outstanding_minor']}, unbilled {$readiness['unbilled_fee_minor']} minor units). Settle it first; nothing is written off.");
            }

            $version = $this->establishPaygPricing($business, $pricingChoice, $actorId);

            $mode = BusinessBillingMode::query()->create([
                'business_id' => $businessId, 'mode' => BusinessBillingMode::MODE_PREPAID, 'source' => BusinessBillingMode::SOURCE_SWITCHED,
                'effective_from' => now(), 'set_by_id' => $actorId, 'reason' => $reason,
                'readiness_snapshot' => $readiness + ['pricing_choice' => $pricingChoice, 'pricing_version_id' => (string) $version->id],
            ]);
            app(CommercialAuditService::class)->record($businessId, 'billing_mode_switched_to_prepaid', $mode, 'user', $actorId, $reason, null, ['mode' => BusinessBillingMode::MODE_LEGACY], ['mode' => BusinessBillingMode::MODE_PREPAID, 'pricing_choice' => $pricingChoice, 'pricing_version_id' => (string) $version->id]);

            return $mode;
        });
    }

    /** Starts the restaurant's PAYG pricing now (superseding its weekly version, or creating one when it has none). */
    public function establishPaygPricing(Business $business, string $choice, string $actorId): BusinessBillingPricingVersion
    {
        $pricing = app(CommercialPricingVersionService::class);
        $resolver = app(PaygPricingResolver::class);
        $now = now();
        $current = $pricing->resolve((string) $business->id, $now);

        if ($current === null) {
            if ($choice === self::PRICING_KEEP_CURRENT) {
                throw new CommercialAccountingException('COMMERCIAL_BILLING_MODE_NO_PRICING_TO_KEEP: This restaurant has no pricing to keep. Choose '.self::PRICING_PAYG_TERMS.'.');
            }

            return $pricing->create((string) $business->id, $resolver->attributes($business, app(PaygPricingSettingsService::class)->effectiveAt($now), $now), $actorId);
        }

        $from = $resolver->afterLastBilledOrder($current, $current->effective_from->copy()->addSecond());
        if ($from->lessThan($now)) {
            $from = $now->copy()->startOfSecond();
        }
        if ($from->greaterThan($now)) {
            // An order priced by its completion date finished within this second, so the old price cannot end before the next one.
            throw new CommercialAccountingException('COMMERCIAL_BILLING_MODE_ORDER_JUST_COMPLETED: An order finished in this very second. Try again in a few seconds; nothing was changed.');
        }
        $attributes = $choice === self::PRICING_KEEP_CURRENT
            ? $resolver->overrideAttributes($business, $current, $from)
            : $resolver->attributes($business, app(PaygPricingSettingsService::class)->effectiveAt($from), $from);

        return $pricing->supersede((string) $business->id, $attributes, 'Moved to prepaid PAYG billing ('.$choice.')', $actorId);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
