<?php

namespace Tests\Feature\MonthlyPhase3\Lifecycle;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase1\MonthlyFixtures;

/** Builders for the monthly lifecycle tests. Subscriptions are created through the service only (no endpoint creates one in Phase 3). */
trait LifecycleFixtures
{
    use MonthlyFixtures;

    private int $lcSeq = 0;

    protected function setGrace(?int $hours = 72): void
    {
        config(['commercial_billing.subscription.grace_hours' => $hours]);
    }

    /** @param list<string> $features @param array<string, int> $limits */
    protected function publishedVersion(array $features = ['ai_bot', 'order_placement', 'web_ordering', 'analytics'], array $limits = [], int $price = 500000, string $name = 'Growth'): SubscriptionPlanVersion
    {
        $n = ++$this->lcSeq;
        $plan = SubscriptionPlan::create(['slug' => 'plan-'.$n.'-'.Str::lower(Str::random(4)), 'internal_name' => $name.' '.$n, 'status' => 'published', 'visibility' => 'public', 'ever_published' => true]);

        return $this->versionOf($plan, 1, $features, $limits, $price, $name);
    }

    protected function versionOf(SubscriptionPlan $plan, int $version, array $features, array $limits, int $price, string $name): SubscriptionPlanVersion
    {
        return SubscriptionPlanVersion::create([
            'plan_id' => $plan->id, 'version' => $version, 'name' => $name, 'price_minor' => $price, 'currency' => 'PKR', 'interval' => 'month',
            'features' => $features, 'limits' => $limits, 'status' => 'published', 'published_at' => now(),
        ]);
    }

    /** A monthly restaurant (model history says monthly). Trial dates are set only when given (the trial dates are immutable afterwards). */
    protected function monthlyBusiness(?CarbonImmutable $trialStart = null, ?CarbonImmutable $trialEnds = null, string $timezone = 'UTC'): Business
    {
        $business = Business::create([
            'name' => 'Monthly '.uniqid(), 'slug' => 'monthly-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR',
            'timezone' => $timezone, 'is_active' => true, 'approval_status' => 'approved',
            'trial_started_at' => $trialStart, 'trial_ends_at' => $trialEnds,
        ]);
        $this->addHistory($business, 1, 'monthly_subscription', now()->subYears(2));

        return $business->fresh();
    }

    protected function startSubscription(Business $business, ?SubscriptionPlanVersion $version = null, ?CarbonImmutable $at = null): BusinessSubscription
    {
        return app(SubscriptionService::class)->start($business, $version ?? $this->publishedVersion(), $at);
    }

    /** A verified payment for a subscription's invoice, built straight into the tables the period writer reads. */
    protected function verifiedPayment(BusinessSubscription $subscription, ?SubscriptionPlanVersion $version = null, ?CarbonImmutable $periodStart = null): SubscriptionPayment
    {
        $version ??= SubscriptionPlanVersion::findOrFail($subscription->plan_version_id);
        $n = ++$this->lcSeq;
        $invoice = SubscriptionInvoice::create([
            'invoice_number' => 'OPS-TEST-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT), 'business_id' => $subscription->business_id, 'subscription_id' => $subscription->id,
            'plan_version_id' => $version->id, 'plan_snapshot' => ['name' => $version->name], 'amount_minor' => (int) $version->price_minor, 'currency' => 'PKR', 'kind' => 'renewal',
            'expected_period_start' => $periodStart ?? CarbonImmutable::now()->addDays($n), 'issued_at' => now(), 'due_at' => now()->addDays(7), 'status' => 'paid', 'paid_at' => now(),
            'issue_key' => 'k-'.$n.'-'.Str::random(6),
        ]);
        $submitter = User::factory()->create();

        return SubscriptionPayment::create([
            'business_id' => $subscription->business_id, 'subscription_invoice_id' => $invoice->id, 'amount_minor' => (int) $version->price_minor, 'payment_method' => 'bank_transfer',
            'external_reference' => 'REF-'.$n, 'reference_key' => 'ref-key-'.$n.'-'.Str::random(6), 'status' => 'pending_verification', 'accepted_plan_version_id' => $version->id,
            'accepted_amount_minor' => (int) $version->price_minor, 'accepted_at' => now(), 'submitted_by_id' => $submitter->id, 'submitted_at' => now(), 'idempotency_key' => 'idem-'.$n.'-'.Str::random(6),
        ]);
    }

    protected function actor(): string
    {
        return (string) Str::uuid();
    }

    protected function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    protected function superAdmin(): User
    {
        return User::factory()->create(['is_superadmin' => true]);
    }

    protected function liveTransitions(string $businessId): array
    {
        return DB::table('subscription_status_transitions')->where('business_id', $businessId)->orderBy('sequence')->pluck('to_state')->all();
    }
}
