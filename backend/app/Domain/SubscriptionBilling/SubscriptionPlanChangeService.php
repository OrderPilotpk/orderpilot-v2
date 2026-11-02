<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class SubscriptionPlanChangeService
{
    public function __construct(private readonly BillingContractResolver $contracts, private readonly BusinessStaffSeatService $seats, private readonly SubscriptionAuditService $audit) {}

    public function pending(Business $business): ?array
    {
        $change = SubscriptionPlanChange::query()->where('business_id', $business->id)->where('pending_guard', 'pending')->first();
        return $change ? $this->present($change) : null;
    }

    public function preview(Business $business, string $targetVersionId): array
    {
        $now = CarbonImmutable::now();
        $sub = BusinessSubscription::query()->with('planVersion.plan')->where('business_id', $business->id)->where('current_guard', 'current')->first();
        $target = SubscriptionPlanVersion::query()->with('plan')->find($targetVersionId);
        $boundary = $sub?->current_period_end ? CarbonImmutable::instance($sub->current_period_end) : null;
        $invoices = $sub ? SubscriptionInvoice::query()->where('subscription_id', $sub->id)->orderBy('id')->get() : collect();
        $payments = SubscriptionPayment::query()->where('business_id', $business->id)->whereIn('status', ['pending_verification', 'verified'])->orderBy('id')->get();
        $pending = $this->pending($business);
        $reason = null;
        if ($this->contracts->resolveForBusinessAt($business->id, $now)?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) $reason = 'Only a current Monthly business may change plan.';
        elseif (! $business->is_active) $reason = 'Suspended businesses require access review before a plan change.';
        elseif (! $sub || $sub->status !== 'active' || ! $boundary || $boundary->lessThanOrEqualTo($now) || $sub->cancel_at_period_end) $reason = 'Plan change requires an active, continuing, paid Monthly period.';
        elseif ($pending) $reason = 'A plan change is already scheduled. Cancel it before scheduling another.';
        elseif (! $target || ! $target->plan?->is_active || ! $target->plan?->is_public || ! $target->effective_from || $target->effective_from->greaterThan($boundary) || ($target->effective_until && $target->effective_until->lessThanOrEqualTo($boundary))) $reason = 'Select a published plan version valid through the billing boundary.';
        elseif ($target->id === $sub->plan_version_id) $reason = 'The selected version is already active.';
        elseif ($target->currency !== $sub->currency) $reason = 'Currency changes require separate financial review.';
        elseif ($invoices->contains(fn ($i) => $i->invoice_status === 'finalized' && $i->period_start && $i->period_start->greaterThanOrEqualTo($boundary))) $reason = 'A finalized renewal invoice already exists; it cannot be rewritten.';
        elseif ($invoices->contains(fn ($i) => $i->invoice_status === 'finalized' && (int) $i->outstanding_minor > 0)) $reason = 'Clear existing invoice balances before scheduling a plan change.';
        elseif ($payments->contains(fn ($p) => $p->status === 'pending_verification')) $reason = 'A payment claim is pending verification.';
        elseif (! $invoices->contains(fn ($i) => $i->invoice_status === 'finalized' && $i->period_start?->equalTo($sub->current_period_start) && $i->period_end?->equalTo($boundary) && $i->collection_status === 'paid' && (int) $i->outstanding_minor === 0 && (int) $i->settled_minor >= (int) $i->final_payable_minor)) $reason = 'Current paid-period coverage is not established.';
        $current = $sub?->planVersion;
        $oldFeatures = $current?->features_snapshot ?? [];
        $newFeatures = $target?->features_snapshot ?? [];
        $staff = $this->seats->getActiveStaffCount($business);
        $snapshot = [
            'business' => $business->only(['id', 'is_active', 'metadata', 'timezone', 'updated_at']),
            'subscription' => $sub?->only(['id', 'plan_id', 'plan_version_id', 'status', 'current_period_start', 'current_period_end', 'currency', 'cancel_at_period_end', 'updated_at']),
            'target' => $target?->only(['id', 'plan_id', 'price_minor', 'currency', 'staff_limit', 'features_snapshot', 'effective_from', 'effective_until', 'updated_at']),
            'target_plan' => $target?->plan?->only(['id', 'is_active', 'is_public', 'updated_at']),
            'invoices' => $invoices->map(fn ($i) => $i->only(['id', 'invoice_status', 'collection_status', 'period_start', 'period_end', 'final_payable_minor', 'settled_minor', 'outstanding_minor', 'updated_at']))->all(),
            'payments' => $payments->map(fn ($p) => $p->only(['id', 'status', 'updated_at']))->all(),
            'pending' => $pending,
            'active_staff' => $staff,
        ];
        return [
            'business_id' => $business->id, 'subscription_id' => $sub?->id, 'current_plan' => $current ? ['plan_id' => $current->plan_id, 'version_id' => $current->id, 'name' => $current->plan?->name, 'price_minor' => (int) $current->price_minor, 'currency' => $current->currency, 'staff_limit' => (int) $current->staff_limit, 'features' => $oldFeatures] : null,
            'target_plan' => $target ? ['plan_id' => $target->plan_id, 'version_id' => $target->id, 'name' => $target->plan?->name, 'price_minor' => (int) $target->price_minor, 'currency' => $target->currency, 'staff_limit' => (int) $target->staff_limit, 'features' => $newFeatures] : null,
            'features_gained' => array_keys(array_filter($newFeatures, fn ($enabled, $key) => $enabled && ! ($oldFeatures[$key] ?? false), ARRAY_FILTER_USE_BOTH)),
            'features_lost' => array_keys(array_filter($oldFeatures, fn ($enabled, $key) => $enabled && ! ($newFeatures[$key] ?? false), ARRAY_FILTER_USE_BOTH)),
            'active_staff' => $staff, 'staff_over_target_limit' => $target ? max(0, $staff - (int) $target->staff_limit) : null,
            'effective_at' => $boundary?->toIso8601String(), 'paid_through' => $boundary?->toIso8601String(), 'business_timezone' => $business->timezone ?: 'UTC',
            'pending_change' => $pending, 'existing_renewal_invoices' => $invoices->filter(fn ($i) => $boundary && $i->period_start?->greaterThanOrEqualTo($boundary))->map(fn ($i) => ['id' => $i->id, 'status' => $i->invoice_status, 'period_start' => $i->period_start?->toIso8601String()])->values()->all(),
            'payment_claims' => $payments->map(fn ($p) => ['id' => $p->id, 'status' => $p->status])->all(),
            'financially_safe' => $reason === null, 'blocking_reason' => $reason, 'state_version' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
        ];
    }

    public function confirm(Business $business, string $targetVersionId, string $reason, string $idempotencyKey, string $stateVersion, string $actorId): array
    {
        $reason = trim($reason);
        if ($reason === '' || ! Str::isUuid($idempotencyKey)) throw new LogicException('PLAN_CHANGE_INPUT_INVALID: Reason and UUID idempotency key are required.');
        return DB::transaction(function () use ($business, $targetVersionId, $reason, $idempotencyKey, $stateVersion, $actorId) {
            $sub = BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', 'current')->lockForUpdate()->firstOrFail();
            $lockedBusiness = Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            $prior = SubscriptionPlanChange::query()->where('business_id', $business->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($prior) {
                if ($prior->to_version_id !== $targetVersionId || $prior->reason !== $reason) throw new LogicException('PLAN_CHANGE_IDEMPOTENCY_CONFLICT: Key used for another request.');
                return $this->present($prior);
            }
            SubscriptionInvoice::query()->where('subscription_id', $sub->id)->orderBy('id')->lockForUpdate()->get();
            $preview = $this->preview($lockedBusiness, $targetVersionId);
            if (! hash_equals($stateVersion, $preview['state_version'])) throw new LogicException('PLAN_CHANGE_STALE_PREVIEW: Refresh the preview.');
            if (! $preview['financially_safe']) throw new LogicException('PLAN_CHANGE_BLOCKED: '.$preview['blocking_reason']);
            $change = SubscriptionPlanChange::create(['business_id' => $business->id, 'subscription_id' => $sub->id, 'from_plan_id' => $sub->plan_id, 'from_version_id' => $sub->plan_version_id, 'to_plan_id' => $preview['target_plan']['plan_id'], 'to_version_id' => $targetVersionId, 'effective_at' => $sub->current_period_end, 'status' => 'pending', 'pending_guard' => 'pending', 'actor_id' => $actorId, 'reason' => $reason, 'idempotency_key' => $idempotencyKey, 'metadata' => ['state_version' => $stateVersion]]);
            $this->audit->record($business->id, $sub->id, 'subscription_plan_change_scheduled', $actorId, ['plan_version_id' => $sub->plan_version_id], ['target_version_id' => $targetVersionId, 'effective_at' => $change->effective_at->toIso8601String()], ['reason' => $reason, 'change_id' => $change->id, 'idempotency_key' => $idempotencyKey]);
            return $this->present($change);
        }, 3);
    }

    public function cancel(Business $business, string $changeId, string $reason, string $actorId): array
    {
        return DB::transaction(function () use ($business, $changeId, $reason, $actorId) {
            $sub = BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', 'current')->lockForUpdate()->firstOrFail();
            $change = SubscriptionPlanChange::query()->where('business_id', $business->id)->where('subscription_id', $sub->id)->lockForUpdate()->findOrFail($changeId);
            if ($change->status !== 'pending' || CarbonImmutable::now()->greaterThanOrEqualTo($change->effective_at)) throw new LogicException('PLAN_CHANGE_CANCELLATION_BLOCKED: Pending change reached its boundary.');
            if (SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('period_start', $change->effective_at)->where('invoice_status', 'finalized')->exists()) throw new LogicException('PLAN_CHANGE_CANCELLATION_BLOCKED: A finalized target invoice already exists.');
            $change->update(['status' => 'cancelled', 'pending_guard' => null, 'cancelled_at' => now()]);
            $this->audit->record($business->id, $sub->id, 'subscription_plan_change_cancelled', $actorId, ['status' => 'pending'], ['status' => 'cancelled'], ['change_id' => $change->id, 'reason' => trim($reason)]);
            return $this->present($change);
        }, 3);
    }

    private function present(SubscriptionPlanChange $change): array
    {
        return $change->only(['id', 'business_id', 'subscription_id', 'from_plan_id', 'from_version_id', 'to_plan_id', 'to_version_id', 'status', 'reason']) + ['effective_at' => $change->effective_at?->toIso8601String(), 'business_timezone' => Business::query()->whereKey($change->business_id)->value('timezone') ?: 'UTC'];
    }
}
