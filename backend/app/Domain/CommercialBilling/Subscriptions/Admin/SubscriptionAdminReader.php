<?php

namespace App\Domain\CommercialBilling\Subscriptions\Admin;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionState;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlanVersion;
use App\Models\SubscriptionStatusTransition;
use Carbon\CarbonImmutable;

/** Read side of the SuperAdmin subscription controls: everything Business 360 needs about one restaurant's subscription, in one call. Writes nothing. */
class SubscriptionAdminReader
{
    public function __construct(
        private readonly SubscriptionStatusReader $reader,
        private readonly BillingModeService $modes,
        private readonly PendingTransitionGuard $transitions,
    ) {}

    /** @return array<string, mixed> */
    public function detail(Business $business, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $businessId = (string) $business->id;
        $model = $this->modes->modelOrNull($businessId);
        $subscription = $this->reader->subscriptionFor($business);
        $pending = $this->transitions->hasPending($businessId);
        $current = $subscription !== null && $subscription->current_guard === BusinessSubscription::GUARD_CURRENT;

        return [
            'business_id' => $businessId,
            'billing_model' => $model,
            'servicing_enabled' => (bool) config('commercial_billing.monthly.servicing_enabled', false),
            'transition_pending' => $pending,
            'can_assign' => $model === 'monthly_subscription' && $business->approval_status === 'approved' && ! $current,
            'subscription' => $subscription === null ? null : $this->subscription($subscription, $now),
            'actions' => $this->actions($subscription, $current, $pending, $now),
        ];
    }

    /** @return array<string, mixed> */
    private function subscription(BusinessSubscription $s, CarbonImmutable $now): array
    {
        $status = $this->reader->statusOf($s, $now);
        $periods = SubscriptionPeriod::query()->where('subscription_id', $s->id)->orderBy('starts_at')->get();
        $invoices = SubscriptionInvoice::query()->where('subscription_id', $s->id)->orderByDesc('issued_at')->get();
        $versionIds = collect([$s->plan_version_id, $s->scheduled_plan_version_id])->merge($periods->pluck('plan_version_id'))->merge($invoices->pluck('plan_version_id'))->filter()->unique()->values();
        $versions = SubscriptionPlanVersion::query()->whereIn('id', $versionIds)->get()->keyBy('id');

        return [
            'id' => $s->id,
            'lock_version' => (int) $s->lock_version,
            'is_current' => $s->current_guard === BusinessSubscription::GUARD_CURRENT,
            'state' => $status->state,
            'status' => $status->toArray(),
            'started_at' => $s->started_at?->toIso8601String(),
            'trial_ends_at' => $s->trial_ends_at?->toIso8601String(),
            'grace_allowed' => (bool) $s->grace_allowed,
            'timezone' => $s->timezone,
            'plan_version' => $this->version($versions->get($s->plan_version_id)),
            'cancellation' => [
                'at_period_end' => (bool) $s->cancel_at_period_end, 'effective_at' => $s->cancelled_at?->toIso8601String(), 'reason' => $s->cancel_reason,
                'closed' => $s->current_guard !== BusinessSubscription::GUARD_CURRENT && $s->cancelled_at !== null,
            ],
            'scheduled_change' => $s->scheduled_plan_version_id === null ? null : [
                'plan_version' => $this->version($versions->get($s->scheduled_plan_version_id)),
                'effective_period_start' => $s->scheduled_effective_period_start?->toIso8601String(), 'notice_at' => $s->scheduled_notice_at?->toIso8601String(),
                'price_delta_minor' => (int) ($versions->get($s->scheduled_plan_version_id)?->price_minor ?? 0) - (int) ($versions->get($s->plan_version_id)?->price_minor ?? 0),
            ],
            'coverage_timeline' => $periods->map(fn (SubscriptionPeriod $p) => [
                'id' => $p->id, 'starts_at' => $p->starts_at->toIso8601String(), 'ends_at' => $p->ends_at->toIso8601String(), 'source' => $p->source,
                'reason' => $p->reason, 'plan_version' => $this->version($versions->get($p->plan_version_id)),
                'voided' => $p->voided_at !== null, 'voided_at' => $p->voided_at?->toIso8601String(), 'void_reason' => $p->void_reason,
            ])->values()->all(),
            'invoices_summary' => [
                'total' => $invoices->count(), 'open' => $invoices->where('status', SubscriptionInvoice::STATUS_OPEN)->count(),
                'paid' => $invoices->where('status', SubscriptionInvoice::STATUS_PAID)->count(), 'void' => $invoices->where('status', SubscriptionInvoice::STATUS_VOID)->count(),
                'open_amount_minor' => (int) $invoices->where('status', SubscriptionInvoice::STATUS_OPEN)->sum('amount_minor'),
                'latest' => $invoices->first() === null ? null : [
                    'id' => $invoices->first()->id, 'invoice_number' => $invoices->first()->invoice_number, 'status' => $invoices->first()->status,
                    'kind' => $invoices->first()->kind, 'amount_minor' => (int) $invoices->first()->amount_minor, 'due_at' => $invoices->first()->due_at?->toIso8601String(),
                ],
            ],
            'plan_version_history' => $versionIds->map(fn ($id) => $this->version($versions->get($id)))->filter()->values()->all(),
            'transitions' => SubscriptionStatusTransition::query()->where('subscription_id', $s->id)->orderBy('sequence')->get()->map(fn ($t) => [
                'sequence' => (int) $t->sequence, 'from_state' => $t->from_state, 'to_state' => $t->to_state, 'cause' => $t->cause, 'at' => $t->at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** What the screen may offer now. The server still enforces every rule; this only keeps the UI honest. @return array<string, bool> */
    private function actions(?BusinessSubscription $s, bool $current, bool $pending, CarbonImmutable $now): array
    {
        $open = $current && ! $pending;
        $cancelling = $s !== null && (bool) $s->cancel_at_period_end;
        $cancelledAt = $s?->cancelled_at ? CarbonImmutable::instance($s->cancelled_at) : null;
        $closedNow = $s !== null && $cancelledAt !== null && $cancelledAt->lessThanOrEqualTo($now);

        return [
            'cancel_at_period_end' => $open && ! $cancelling && $cancelledAt === null,
            'cancel_immediately' => $open && ! $closedNow,
            'uncancel' => $open && $cancelling && ! $closedNow,
            'complimentary' => $open && ! $closedNow,
            'schedule_plan_change' => $open && ! $cancelling && $cancelledAt === null && $s?->scheduled_plan_version_id === null,
            'cancel_plan_change' => $open && $s?->scheduled_plan_version_id !== null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function version(?SubscriptionPlanVersion $v): ?array
    {
        return $v === null ? null : ['id' => $v->id, 'plan_id' => $v->plan_id, 'name' => $v->name, 'version' => (int) $v->version, 'price_minor' => (int) $v->price_minor, 'currency' => $v->currency];
    }
}
