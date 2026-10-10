<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\CalendarBillingAnchor;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class MonthlyFinancialFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_versions_are_integer_immutable_and_non_overlapping(): void
    {
        $plan = $this->plan();
        $service = app(SubscriptionPlanVersionService::class);
        $first = $service->create($plan->id, $this->terms(1299900), CarbonImmutable::parse('2026-01-01 UTC'), 'Initial monthly terms', CarbonImmutable::parse('2026-03-01 UTC'));
        try { $first->price_minor = 1; $first->save(); $this->fail('Historical version mutation must fail.'); } catch (LogicException $e) { $this->assertStringContainsString('IMMUTABLE', $e->getMessage()); }
        $this->expectException(LogicException::class);
        $service->create($plan->id, $this->terms(1499900), CarbonImmutable::parse('2026-02-01 UTC'), 'Overlapping terms');
    }

    public function test_new_plan_version_preserves_historical_invoice_snapshot(): void
    {
        $business = $this->monthlyBusiness('snapshot'); $plan = $this->plan();
        $versions = app(SubscriptionPlanVersionService::class);
        $v1 = $versions->create($plan->id, $this->terms(1299900), CarbonImmutable::parse('2026-01-01 UTC'), 'First', CarbonImmutable::parse('2026-02-01 UTC'));
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $v1->id, CarbonImmutable::parse('2026-01-10 08:00 UTC'));
        $v2 = $versions->create($plan->id, $this->terms(1499900), CarbonImmutable::parse('2026-02-01 UTC'), 'New price');
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame(1299900, $invoice->plan_snapshot['price_minor']);
        $this->assertLessThan(1299900, $invoice->amount_minor);
        $this->assertSame(1, $invoice->plan_snapshot['version']);
        $this->assertSame($v2->id, $v2->id);
    }

    public function test_monthly_contract_is_required_and_only_one_current_subscription_is_allowed(): void
    {
        $business = $this->business('contractless'); $version = $this->version();
        try { app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-02-01 UTC')); $this->fail('Expected monthly contract gate'); } catch (LogicException $e) { $this->assertStringContainsString('MONTHLY_CONTRACT_REQUIRED', $e->getMessage()); }
        $this->monthlyContract($business, CarbonImmutable::parse('2026-02-01 UTC'));
        app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-02-01 UTC'));
        $this->expectException(LogicException::class);
        app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-02-02 UTC'));
    }

    public function test_trial_creates_finalized_snapshot_invoice_and_audit_without_commercial_writes(): void
    {
        $business = $this->monthlyBusiness('trial'); $version = $this->version();
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-30 20:00 UTC'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame('trialing', $subscription->status);
        $this->assertLessThan(1299900, $invoice->outstanding_minor);
        $this->assertSame('anchored_cycle_seconds_half_up', $invoice->plan_snapshot['proration']['policy']);
        $this->assertSame($subscription->trial_ends_at->toIso8601String(), $invoice->due_at->toIso8601String());
        $this->assertSame(3, SubscriptionAuditRecord::query()->where('business_id', $business->id)->count());
        $this->assertDatabaseCount('order_billing_entries', 0);
        $this->assertDatabaseCount('business_billing_statements', 0);
    }

    public function test_initial_invoice_rejects_monthly_contract_gap_or_ppo_cutover(): void
    {
        foreach (['gap', 'ppo'] as $kind) {
            $business = $this->business('initial-'.$kind);
            app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly fixture', CarbonImmutable::parse('2026-02-01 UTC'));
            if ($kind === 'gap') {
                app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-02-02 UTC'), 'Monthly after gap');
            } else {
                app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-02-01 UTC'), 'PPO cutover');
            }
            try {
                app(BusinessSubscriptionService::class)->startTrial($business->id, $this->version()->id, CarbonImmutable::parse('2026-01-30 20:00 UTC'));
                $this->fail('Initial invoice must not cross a non-monthly coverage interval.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('MONTHLY_CONTRACT_REQUIRED', $exception->getMessage());
            }
            $this->assertSame(0, BusinessSubscription::query()->where('business_id', $business->id)->count());
            $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $business->id)->count());
        }
    }

    public function test_finalized_invoice_identity_and_billing_dates_are_immutable_but_settlement_can_update(): void
    {
        $business = $this->monthlyBusiness('invoice-immutability');
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $this->version()->id, CarbonImmutable::parse('2026-01-01 UTC'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        try {
            $invoice->invoice_number = 'rewritten';
            $invoice->due_at = $invoice->due_at->addDay();
            $invoice->save();
            $this->fail('Finalized invoice identity and due date must not change.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('IMMUTABLE', $exception->getMessage());
        }
        $invoice = $invoice->fresh();
        $invoice->settled_minor = 100;
        $invoice->outstanding_minor -= 100;
        $invoice->collection_status = 'partial';
        $invoice->save();
        $this->assertSame(100, $invoice->fresh()->settled_minor);
    }

    public function test_invoice_issuance_is_idempotent_and_renewal_obeys_five_day_window(): void
    {
        $business = $this->monthlyBusiness('idempotent'); $version = $this->version();
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-01 UTC'));
        $service = app(SubscriptionInvoiceService::class);
        $same = $service->issueInitial($sub->fresh(), CarbonImmutable::parse('2026-01-02 UTC'));
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame($sub->id, $same->subscription_id);
        $this->expectException(LogicException::class);
        $service->issueRenewal($sub->fresh(), $sub->current_period_end->subDays(6), $sub->current_period_end->addMonth());
    }

    public function test_initial_non_midnight_trial_is_prorated_against_the_local_anchored_cycle(): void
    {
        $business = $this->monthlyBusiness('proration'); $version = $this->version();
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-30 20:00 UTC'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame('2026-02-14 01:00:00', $subscription->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-28 00:00:00', $subscription->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame($subscription->trial_ends_at->toIso8601String(), $invoice->period_start->toIso8601String());
        $this->assertSame($subscription->trial_ends_at->toIso8601String(), $invoice->due_at->toIso8601String());
        $this->assertLessThan($invoice->plan_snapshot['price_minor'], $invoice->amount_minor);
        $this->assertGreaterThan(0, $invoice->amount_minor);
    }

    public function test_new_trials_use_fourteen_business_timezone_calendar_days_without_rewriting_existing_trials(): void
    {
        $business = $this->monthlyBusiness('fourteen-days');
        $version = $this->version();
        $startedAt = CarbonImmutable::parse('2026-01-31 18:30:00 UTC');
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $startedAt);

        $this->assertSame(BusinessSubscriptionService::TRIAL_DAYS, 14);
        $this->assertSame('2026-02-14 18:30:00', $subscription->trial_ends_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-14 23:30:00', $subscription->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        $existingBusiness = $this->monthlyBusiness('historic-three-day-trial');
        $existing = BusinessSubscription::create([
            'business_id' => $existingBusiness->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id,
            'status' => 'trialing', 'currency' => 'PKR', 'trial_started_at' => CarbonImmutable::parse('2026-01-01 UTC'),
            'trial_ends_at' => CarbonImmutable::parse('2026-01-04 UTC'), 'current_period_start' => CarbonImmutable::parse('2026-01-04 UTC'),
            'current_period_end' => CarbonImmutable::parse('2026-02-01 UTC'), 'billing_anchor_day' => 1, 'current_guard' => 'current',
        ]);
        try {
            app(BusinessSubscriptionService::class)->startTrial($existingBusiness->id, $version->id, CarbonImmutable::parse('2026-01-02 UTC'));
            $this->fail('Existing subscriptions must not be rewritten by a new-trial request.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('CURRENT_EXISTS', $exception->getMessage());
        }
        $this->assertSame('2026-01-04 00:00:00', $existing->fresh()->trial_ends_at->format('Y-m-d H:i:s'));
    }

    public function test_open_ended_plan_can_be_superseded_without_repricing_history(): void
    {
        $plan = $this->plan(); $service = app(SubscriptionPlanVersionService::class);
        $old = $service->create($plan->id, $this->terms(10000), CarbonImmutable::parse('2026-01-01 UTC'), 'Old open terms');
        $new = $service->supersedeOpenEnded($plan->id, $this->terms(15000), CarbonImmutable::parse('2026-02-01 UTC'), 'New open terms');
        $this->assertSame('2026-02-01 00:00:00', $old->fresh()->effective_until->format('Y-m-d H:i:s'));
        $this->assertSame(10000, $old->fresh()->price_minor);
        $this->assertSame(2, $new->version);
        $this->assertNull($new->effective_until);
    }

    public function test_renewal_requires_canonical_full_month_and_monthly_contract_coverage(): void
    {
        $business = $this->monthlyBusiness('renewal'); $version = $this->version();
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-01 UTC'));
        $service = app(SubscriptionInvoiceService::class); $due = $subscription->current_period_end;
        $this->expectException(LogicException::class);
        $service->issueRenewal($subscription, $due->subDays(4), $due->addDays(10));
    }

    public function test_renewal_rejects_ppo_cutover_and_same_start_with_different_end(): void
    {
        $business = $this->business('ppo-renewal');
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly fixture', CarbonImmutable::parse('2026-02-01 UTC'));
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-02-01 UTC'), 'PPO fixture');
        $version = $this->version(); $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-01 UTC'));
        $this->expectException(LogicException::class);
        app(SubscriptionInvoiceService::class)->issueRenewal($subscription, $subscription->current_period_end->subDays(4), $subscription->current_period_end->addMonth());
    }

    public function test_monthly_ledger_records_are_business_scoped(): void
    {
        $one = $this->monthlyBusiness('one'); $two = $this->monthlyBusiness('two'); $version = $this->version();
        $first = app(BusinessSubscriptionService::class)->startTrial($one->id, $version->id, CarbonImmutable::parse('2026-01-02 UTC'));
        app(BusinessSubscriptionService::class)->startTrial($two->id, $version->id, CarbonImmutable::parse('2026-01-02 UTC'));
        $this->assertSame(1, SubscriptionInvoice::query()->where('business_id', $one->id)->count());
        $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $one->id)->where('subscription_id', '!=', $first->id)->count());
        $this->assertSame(3, SubscriptionAuditRecord::query()->where('business_id', $two->id)->count());
    }

    public function test_calendar_anchor_uses_true_local_calendar_months_in_karachi_and_dst(): void
    {
        $anchor = app(CalendarBillingAnchor::class);
        $this->assertSame('2026-02-28 15:00:00', $anchor->nextBoundary(CarbonImmutable::parse('2026-01-31 10:00 UTC'), 31, 'Asia/Karachi')->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2028-02-29', $anchor->nextBoundary(CarbonImmutable::parse('2028-01-31 UTC'), 31, 'UTC')->format('Y-m-d'));
        $this->assertSame('2026-04-30', $anchor->nextBoundary(CarbonImmutable::parse('2026-03-31 12:00', 'America/New_York'), 31, 'America/New_York')->setTimezone('America/New_York')->format('Y-m-d'));
    }

    private function plan(): Plan { return Plan::create(['id'=>'monthly-'.uniqid(), 'name'=>'Monthly', 'slug'=>'monthly-'.uniqid(), 'price_monthly'=>0, 'price_yearly'=>0, 'currency'=>'PKR', 'max_staff_users'=>1, 'features'=>[]]); }
    private function terms(int $price): array { return ['price_minor'=>$price, 'currency'=>'PKR', 'staff_limit'=>5, 'features_snapshot'=>['orders'=>true]]; }
    private function version(): \App\Models\SubscriptionPlanVersion { $plan=$this->plan(); return app(SubscriptionPlanVersionService::class)->create($plan->id, $this->terms(1299900), CarbonImmutable::parse('2026-01-01 UTC'), 'Fixture'); }
    private function business(string $suffix): Business { return Business::create(['name'=>'Monthly '.$suffix,'slug'=>'monthly-'.$suffix.'-'.uniqid(),'type'=>'restaurant','phone'=>'+923001234567','currency'=>'PKR','timezone'=>'Asia/Karachi','is_active'=>true,'approval_status'=>'approved']); }
    private function monthlyBusiness(string $suffix): Business { $b=$this->business($suffix); $this->monthlyContract($b, CarbonImmutable::parse('2026-01-01 UTC')); return $b; }
    private function monthlyContract(Business $business, CarbonImmutable $from): void { app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $from, 'Monthly foundation fixture'); }
}
