<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;

/** Builders for the Phase 4 billing-model transition tests (the clock is frozen at T0 by freeze()). */
trait TransitionFixtures
{
    use LifecycleFixtures;

    protected CarbonImmutable $t0;

    protected function freeze(string $utc = '2027-02-10 09:00:00'): void
    {
        $this->t0 = CarbonImmutable::parse($utc, 'UTC');
        Carbon::setTestNow($this->t0);
        CarbonImmutable::setTestNow($this->t0);
    }

    protected function advanceTo(string $utc): void
    {
        $this->t0 = CarbonImmutable::parse($utc, 'UTC');
        Carbon::setTestNow($this->t0);
        CarbonImmutable::setTestNow($this->t0);
    }

    protected function enable(bool $transitions = true, bool $servicing = true): void
    {
        config(['commercial_billing.monthly.transitions_enabled' => $transitions, 'commercial_billing.monthly.servicing_enabled' => $servicing,
            'commercial_billing.subscription.grace_hours' => 72, 'commercial_billing.subscription.invoice_lead_days' => 7]);
    }

    protected function admin(): User
    {
        return User::factory()->create(['is_superadmin' => true]);
    }

    /** A PAYG restaurant whose trial ended long ago (unless dates are given). */
    protected function paygBusiness(?CarbonImmutable $trialEnds = null): Business
    {
        $business = Business::create([
            'name' => 'Payg '.uniqid(), 'slug' => 'payg-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved', 'trial_started_at' => ($trialEnds ?? $this->t0->subDays(60))->subDays(14), 'trial_ends_at' => $trialEnds ?? $this->t0->subDays(60),
        ]);
        $this->markPrepaid($business, $this->t0->subDays(90));

        return $business->fresh();
    }

    /** A monthly restaurant with a current subscription covered until `$coveredUntil` by a paid-style period. */
    protected function monthlyWithPeriod(?CarbonImmutable $coveredUntil = null, ?CarbonImmutable $periodStart = null): array
    {
        $business = $this->monthlyBusiness($this->t0->subDays(90), $this->t0->subDays(76));
        $version = $this->publishedVersion();
        $subscription = app(SubscriptionService::class)->start($business, $version, $this->t0->subDays(60));
        $end = $coveredUntil ?? $this->t0->addDays(10);
        $this->coverage($subscription, $periodStart ?? $end->subMonth(), $end);

        return [$business->fresh(), $subscription->fresh(), $version];
    }

    protected function coverage(BusinessSubscription $subscription, CarbonImmutable $start, CarbonImmutable $end): SubscriptionPeriod
    {
        return SubscriptionPeriod::create([
            'business_id' => $subscription->business_id, 'subscription_id' => $subscription->id, 'plan_version_id' => $subscription->plan_version_id,
            'starts_at' => $start, 'ends_at' => $end, 'source' => SubscriptionPeriod::SOURCE_COMPLIMENTARY, 'subscription_payment_id' => null, 'reason' => 'test coverage',
        ]);
    }

    /**
     * A switch to monthly now issues the first invoice at once when it is due (QA-BILL-13), and an open invoice blocks the way back to PAYG
     * (readiness). Tests that switch straight back first have SuperAdmin void it, as support would.
     */
    protected function voidOpenInvoices(string $businessId): void
    {
        $admin = (string) $this->admin()->id;
        foreach (\App\Models\SubscriptionInvoice::query()->where('business_id', $businessId)->where('status', 'open')->pluck('id') as $id) {
            app(\App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService::class)->voidOpenInvoice((string) $id, $admin, 'Switched straight back to PAYG');
        }
    }

    /** @return array<string, mixed> */
    protected function codes(array $readiness): array
    {
        return array_column($readiness['blockers'], 'code');
    }
}
