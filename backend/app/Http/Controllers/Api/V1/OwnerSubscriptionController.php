<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Agent\Integration\AiDailyRunQuota;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Subscriptions\Admin\SubscriptionAdminService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlanVersion;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/billing/subscription: the owner's and manager's read-only view of the monthly subscription (spec §14.1). The state is the
 * derived one (never a stored status). A restaurant that is not monthly, or has no subscription yet, gets `subscription: null`; the AI usage
 * indicator comes from the existing ai_daily_limit read model (`applies: false` without a plan limit: never "unlimited").
 */
class OwnerSubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionStatusReader $reader,
        private readonly AiDailyRunQuota $quota,
        private readonly BillingModeService $modes,
        private readonly SubscriptionAdminService $control,
    ) {}

    /** The owner stops renewal: coverage already paid for continues to its end; no refund, nothing is ended now. */
    public function cancel(Request $request): JsonResponse
    {
        return $this->change($request, 'cancel');
    }

    /** The owner resumes renewal before the paid period ends. */
    public function uncancel(Request $request): JsonResponse
    {
        return $this->change($request, 'uncancel');
    }

    /**
     * The owner moves to another published plan. No SuperAdmin approval: the change is scheduled for the first renewal boundary (never
     * immediate, no proration, no refund), the owner's acceptance of the exact price shown is the recorded consent, and the existing
     * scheduling rules still refuse anything that would replace an issued invoice or a paid period.
     */
    public function changePlan(Request $request): JsonResponse
    {
        $data = $request->validate(['plan_version_id' => ['required', 'uuid'], 'accepted_price_minor' => ['required', 'integer', 'min:0'], 'consent' => ['required', 'accepted']]);
        $business = CurrentBusinessResolver::get();
        $subscription = $this->modes->isMonthly((string) $business->id) ? $this->reader->subscriptionFor($business) : null;
        if ($subscription === null) {
            return ApiResponse::error('NO_SUBSCRIPTION', 'This restaurant has no monthly subscription.', 404);
        }
        $offered = $this->offeredPlan($subscription, (string) $data['plan_version_id']);
        if ($offered === null) {
            return ApiResponse::error('PLAN_VERSION_NOT_AVAILABLE', 'That plan is no longer available. Review the plans and choose again.', 422);
        }
        if ((int) $offered['price']['amount_minor'] !== (int) $data['accepted_price_minor']) {
            return ApiResponse::error('SUBSCRIPTION_TERMS_CHANGED', 'The price of this plan is not the one you accepted. Review the plans and choose again.', 409);
        }
        $target = SubscriptionPlanVersion::query()->findOrFail($data['plan_version_id']);
        $actor = (string) $request->user()->id;
        $key = trim((string) $request->header('Idempotency-Key', '')) ?: null;
        try {
            $preview = $this->control->planChangePreview($subscription, (string) $target->id, null, true);
            if ($preview['suggested_effective_start'] === null) {
                return ApiResponse::error('PLAN_CHANGE_NO_RENEWAL_BOUNDARY', 'There is no renewal to start the new plan at yet.', 409);
            }
            $this->control->schedulePlanChange(
                (string) $business->id, (string) $target->id, \Carbon\CarbonImmutable::parse($preview['suggested_effective_start']), (int) $preview['price_delta_minor'],
                'Plan change chosen by the restaurant owner', $actor, (int) $subscription->lock_version, 'owner-self-service:'.$actor.':'.$target->id.':'.(int) $data['accepted_price_minor'].(string) $target->currency, $key,
            );
        } catch (SubscriptionException $e) {
            if ($e->errorCode === 'PLAN_CHANGE_TOO_EARLY') {
                return ApiResponse::error($e->errorCode, 'Your next invoice has already been issued, so the plan cannot change from it. Pay it, then choose the new plan again; it will start at the following renewal.', 409, $e->details);
            }

            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
        // A request made under the old approval flow is superseded by the owner's own, confirmed choice (kept as history, never approved by it).
        \App\Models\SubscriptionUpgradeRequest::query()->where('business_id', $business->id)->where('status', \App\Models\SubscriptionUpgradeRequest::PENDING)
            ->update(['status' => \App\Models\SubscriptionUpgradeRequest::WITHDRAWN, 'resolved_at' => now(), 'resolution_note' => 'Superseded by a self-service plan change']);

        return $this->show();
    }

    /** What choosing a plan would do, before the owner confirms: the actual date it starts and the price difference. Changes nothing. */
    public function planChangePreview(Request $request): JsonResponse
    {
        $data = $request->validate(['plan_version_id' => ['required', 'uuid']]);
        $business = CurrentBusinessResolver::get();
        $subscription = $this->modes->isMonthly((string) $business->id) ? $this->reader->subscriptionFor($business) : null;
        if ($subscription === null) {
            return ApiResponse::error('NO_SUBSCRIPTION', 'This restaurant has no monthly subscription.', 404);
        }
        if ($this->offeredPlan($subscription, (string) $data['plan_version_id']) === null) {
            return ApiResponse::error('PLAN_VERSION_NOT_AVAILABLE', 'That plan is no longer available. Review the plans and choose again.', 422);
        }
        try {
            $preview = $this->control->planChangePreview($subscription, (string) $data['plan_version_id'], null, true);
        } catch (SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::success(['effective_start' => $preview['suggested_effective_start'], 'price_delta_minor' => $preview['price_delta_minor'], 'direction' => $preview['direction']]);
    }

    /** Only what the Change plan window offers: published, public, the plan's current version. A private or bespoke plan is never self-service. */
    private function offeredPlan(\App\Models\BusinessSubscription $subscription, string $versionId): ?array
    {
        return collect(app(\App\Domain\CommercialBilling\Subscriptions\Upgrades\UpgradeRecommendations::class)->forFeature(\App\Domain\CommercialBilling\Subscriptions\Upgrades\UpgradeRecommendations::ANY, $this->reader->statusOf($subscription)->entitledVersionId))
            ->firstWhere('plan_version_id', $versionId);
    }

    /** The owner withdraws a scheduled change while no invoice carries the new plan yet. */
    public function cancelPlanChange(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $subscription = $this->modes->isMonthly((string) $business->id) ? $this->reader->subscriptionFor($business) : null;
        if ($subscription === null) {
            return ApiResponse::error('NO_SUBSCRIPTION', 'This restaurant has no monthly subscription.', 404);
        }
        try {
            $this->control->cancelPlanChange((string) $business->id, 'Plan change withdrawn by the restaurant owner', (string) $request->user()->id, (int) $subscription->lock_version, trim((string) $request->header('Idempotency-Key', '')) ?: null);
        } catch (SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return $this->show();
    }

    private function change(Request $request, string $what): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $subscription = $this->modes->isMonthly((string) $business->id) ? $this->reader->subscriptionFor($business) : null;
        if ($subscription === null) {
            return ApiResponse::error('NO_SUBSCRIPTION', 'This restaurant has no monthly subscription.', 404);
        }
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $reason = trim((string) ($data['reason'] ?? '')) ?: ($what === 'cancel' ? 'Cancelled by the restaurant owner' : 'Resumed by the restaurant owner');
        $key = trim((string) $request->header('Idempotency-Key', '')) ?: null;
        $actor = (string) $request->user()->id;
        try {
            $what === 'cancel'
                ? $this->control->cancel((string) $business->id, 'period_end', $reason, $actor, (int) $subscription->lock_version, $key)
                : $this->control->uncancel((string) $business->id, $reason, $actor, (int) $subscription->lock_version, $key);
        } catch (SubscriptionException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return $this->show();
    }

    public function show(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $monthly = $this->modes->isMonthly((string) $business->id);
        $subscription = $monthly ? $this->reader->subscriptionFor($business) : null;
        $status = $subscription ? $this->reader->statusOf($subscription) : null;

        $payload = ['billing_model' => $monthly ? 'monthly_subscription' : ($this->modes->isPrepaid((string) $business->id) ? 'payg' : 'legacy_weekly'), 'subscription' => null,
            // Whether subscription money can be serviced right now (rollout control): lets the page explain a disabled Pay or Cancel up front instead of failing a request.
            'servicing' => ['enabled' => (bool) config('commercial_billing.monthly.servicing_enabled')]];
        if ($subscription !== null && $status !== null) {
            $version = SubscriptionPlanVersion::query()->find($status->entitledVersionId);
            $scheduled = $subscription->scheduled_plan_version_id ? SubscriptionPlanVersion::query()->find($subscription->scheduled_plan_version_id) : null;
            $period = $status->coveringPeriodId ? SubscriptionPeriod::query()->find($status->coveringPeriodId) : null;
            $payload['subscription'] = [
                'id' => $subscription->id,
                'state' => $status->state,
                'started_at' => $subscription->started_at?->toIso8601String(),
                'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                // The end of everything covered, the trial INCLUDED (a PAYG trial carried over at a switch counts): not a payment date.
                'covered_until' => $status->coveredUntil?->toIso8601String(),
                // QA-BILL-13: the end of the latest live paid (or SuperAdmin-granted complimentary) period; null when nothing was ever paid.
                // This, not covered_until, is what "Paid until" may show.
                'paid_until' => ($paidUntil = SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->whereNull('voided_at')->max('ends_at')) === null
                    ? null : \Carbon\CarbonImmutable::parse($paidUntil, 'UTC')->toIso8601String(),
                'grace_ends_at' => $status->graceEndsAt?->toIso8601String(),
                'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
                'cancel_effective_at' => $subscription->cancelled_at?->toIso8601String(),
                'plan' => $version ? $this->planSnapshot($version) : null,
                'covering_period' => $period ? ['id' => $period->id, 'starts_at' => $period->starts_at->toIso8601String(), 'ends_at' => $period->ends_at->toIso8601String(), 'source' => $period->source] : null,
                'scheduled_change' => $scheduled ? ['plan' => $this->planSnapshot($scheduled), 'effective_period_start' => $subscription->scheduled_effective_period_start?->toIso8601String()] : null,
                'flags' => [
                    'invoice_open' => SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', 'open')->exists(),
                    'payment_pending' => SubscriptionPayment::query()->where('business_id', $business->id)->where('status', 'pending_verification')->exists(),
                    'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
                    'in_grace' => $status->state === 'grace',
                    'access_inactive' => $status->inactive(),
                ],
                'next_invoice' => null,     // filled in by the invoicing workstream
            ];
        }
        $payload['ai_usage'] = $this->quota->snapshot($business);

        return ApiResponse::success($payload);
    }

    /** @return array<string, mixed> */
    private function planSnapshot(SubscriptionPlanVersion $version): array
    {
        return ['plan_id' => $version->plan_id, 'version_id' => $version->id, 'version' => $version->version, 'name' => $version->name, 'price_minor' => $version->price_minor, 'currency' => $version->currency, 'interval' => $version->interval];
    }
}
