<?php

namespace Tests\Feature;

use App\Console\Commands\SubscriptionGenerateRenewalInvoicesCommand;
use App\Console\Commands\SubscriptionProcessLifecycleCommand;
use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SubscriptionSchedulerFairnessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(SubscriptionGenerateRenewalInvoicesCommand::CURSOR_KEY);
        Cache::forget(SubscriptionProcessLifecycleCommand::CURSOR_KEY);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_renewal_cursor_visits_five_subscriptions_with_limit_two_wraps_and_reuses_exact_invoices(): void
    {
        $subscriptions = $this->subscriptions(5, settled: true);
        CarbonImmutable::setTestNow($subscriptions->first()->current_period_end->copy()->subDays(4));

        $this->artisan('subscription:generate-renewal-invoices', ['--limit' => 2])
            ->expectsOutput('Monthly renewal invoices processed=2, issued=2, existing=0, skipped=0, errors=0.')
            ->assertSuccessful();
        $this->artisan('subscription:generate-renewal-invoices', ['--limit' => 2])
            ->expectsOutput('Monthly renewal invoices processed=2, issued=2, existing=0, skipped=0, errors=0.')
            ->assertSuccessful();
        $this->artisan('subscription:generate-renewal-invoices', ['--limit' => 2])
            ->expectsOutput('Monthly renewal invoices processed=2, issued=1, existing=1, skipped=0, errors=0.')
            ->assertSuccessful();

        foreach ($subscriptions as $subscription) {
            $this->assertSame(2, SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->count());
        }
        $this->assertSame($subscriptions[0]->id, Cache::get(SubscriptionGenerateRenewalInvoicesCommand::CURSOR_KEY));

        $this->artisan('subscription:generate-renewal-invoices', ['--limit' => 2])
            ->expectsOutput('Monthly renewal invoices processed=2, issued=0, existing=2, skipped=0, errors=0.')
            ->assertSuccessful();
        $this->assertSame($subscriptions[2]->id, Cache::get(SubscriptionGenerateRenewalInvoicesCommand::CURSOR_KEY));
        $this->assertSame(10, SubscriptionInvoice::query()->count());
    }

    public function test_lifecycle_cursor_visits_five_subscriptions_with_limit_two_and_wraps(): void
    {
        $subscriptions = $this->subscriptions(5);
        CarbonImmutable::setTestNow($subscriptions->first()->trial_ends_at->copy()->addDay());

        for ($run = 0; $run < 3; $run++) {
            $this->artisan('subscription:process-lifecycle', ['--limit' => 2])
                ->expectsOutput('Monthly subscription lifecycle processed=2, errors=0.')
                ->assertSuccessful();
        }

        $this->assertSame(5, BusinessSubscription::query()->where('status', 'grace_period')->count());
        $this->assertSame(5, SubscriptionAuditRecord::query()->where('event_type', 'grace_started')->count());
        $this->assertSame($subscriptions[0]->id, Cache::get(SubscriptionProcessLifecycleCommand::CURSOR_KEY));

        $this->artisan('subscription:process-lifecycle', ['--limit' => 2])->assertSuccessful();
        $this->assertSame($subscriptions[2]->id, Cache::get(SubscriptionProcessLifecycleCommand::CURSOR_KEY));
    }

    public function test_deleted_and_terminal_records_do_not_stop_cursor_progression(): void
    {
        $subscriptions = $this->subscriptions(5);
        CarbonImmutable::setTestNow($subscriptions->first()->trial_ends_at->copy()->addDay());
        $this->artisan('subscription:process-lifecycle', ['--limit' => 2])->assertSuccessful();

        SubscriptionInvoice::query()->where('subscription_id', $subscriptions[2]->id)->delete();
        SubscriptionAuditRecord::query()->where('business_subscription_id', $subscriptions[2]->id)->delete();
        $subscriptions[2]->delete();
        $subscriptions[3]->update(['status' => 'cancelled', 'current_guard' => null]);

        $this->artisan('subscription:process-lifecycle', ['--limit' => 2])
            ->expectsOutput('Monthly subscription lifecycle processed=2, errors=0.')
            ->assertSuccessful();

        $this->assertSame('grace_period', $subscriptions[4]->fresh()->status);
        $this->assertSame($subscriptions[0]->id, Cache::get(SubscriptionProcessLifecycleCommand::CURSOR_KEY));
    }

    public function test_lifecycle_failures_consume_the_budget_and_advance_the_cursor(): void
    {
        $subscriptions = $this->subscriptions(3);
        CarbonImmutable::setTestNow($subscriptions->first()->trial_ends_at->copy()->addDay());
        Schema::drop('subscription_audit_records');

        $this->artisan('subscription:process-lifecycle', ['--limit' => 2])
            ->expectsOutput('Monthly subscription lifecycle processed=2, errors=2.')
            ->assertSuccessful();

        $this->assertSame($subscriptions[1]->id, Cache::get(SubscriptionProcessLifecycleCommand::CURSOR_KEY));
        $this->assertSame(3, BusinessSubscription::query()->where('status', 'trialing')->count());
    }

    public function test_one_renewal_failure_does_not_starve_the_next_subscription(): void
    {
        $subscriptions = $this->subscriptions(3, settled: true);
        $first = $subscriptions[0];
        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $first->business_id)->sole();
        $contract->update(['effective_until' => $first->current_period_end]);
        app(BillingContractService::class)->create($first->business_id, BusinessBillingContract::MODEL_PAY_PER_ORDER, $first->current_period_end, 'PPO cutover fixture');
        CarbonImmutable::setTestNow($first->current_period_end->copy()->subDays(4));

        $this->artisan('subscription:generate-renewal-invoices', ['--limit' => 2])
            ->expectsOutput('Monthly renewal invoices processed=2, issued=1, existing=0, skipped=0, errors=1.')
            ->assertSuccessful();

        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $first->id)->count());
        $this->assertSame(2, SubscriptionInvoice::query()->where('subscription_id', $subscriptions[1]->id)->count());
        $this->assertSame($subscriptions[1]->id, Cache::get(SubscriptionGenerateRenewalInvoicesCommand::CURSOR_KEY));
    }

    public function test_five_day_window_and_cancelled_subscriptions_remain_protected(): void
    {
        $subscriptions = $this->subscriptions(2, settled: true);
        $subscriptions[1]->update(['status' => 'cancelled', 'current_guard' => null]);
        CarbonImmutable::setTestNow($subscriptions[0]->current_period_end->copy()->subDays(6));

        $this->artisan('subscription:generate-renewal-invoices', ['--limit' => 2])
            ->expectsOutput('Monthly renewal invoices processed=1, issued=0, existing=0, skipped=1, errors=0.')
            ->assertSuccessful();

        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscriptions[0]->id)->count());
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscriptions[1]->id)->count());
    }

    /** @return Collection<int, BusinessSubscription> */
    private function subscriptions(int $count, bool $settled = false): Collection
    {
        $version = $this->version();
        $subscriptions = collect();
        for ($index = 1; $index <= $count; $index++) {
            $business = Business::create(['name' => "Scheduler {$index}", 'slug' => 'scheduler-'.$index.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
            app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Scheduler fixture');
            $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-01 UTC'));
            if ($settled) {
                $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
                $invoice->update(['settled_minor' => $invoice->final_payable_minor, 'outstanding_minor' => 0, 'collection_status' => 'paid']);
                $subscription->update(['status' => 'active']);
            }
            $subscriptions->push($subscription->fresh());
        }

        return $subscriptions->sortBy('id')->values();
    }

    private function version(): SubscriptionPlanVersion
    {
        $plan = Plan::create(['id' => 'scheduler-plan-'.uniqid(), 'name' => 'Scheduler Monthly', 'slug' => 'scheduler-plan-'.uniqid(), 'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'PKR', 'max_staff_users' => 1, 'features' => []]);

        return app(SubscriptionPlanVersionService::class)->create($plan->id, ['price_minor' => 1000, 'currency' => 'PKR', 'staff_limit' => 1, 'features_snapshot' => []], CarbonImmutable::parse('2026-01-01 UTC'), 'Scheduler fixture');
    }
}
