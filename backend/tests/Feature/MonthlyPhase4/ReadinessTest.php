<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Transitions\ModelTransitionReadinessService;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessWallet;
use App\Models\CommercialFinanceIncident;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** MT-2: every blocker of a switch, returned together; the add-on rule; unsupported source; a transition never blocks itself. */
class ReadinessTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    private ModelTransitionReadinessService $readiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze();
        $this->enable();
        $this->readiness = app(ModelTransitionReadinessService::class);
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function toMonthly(Business $b, ?string $plan = null): array
    {
        return $this->readiness->preview($b, 'monthly_subscription', null, null, $plan);
    }

    private function toPayg(Business $b, $when = null, ?string $ignore = null): array
    {
        return $this->readiness->preview($b, 'payg', $when, $ignore);
    }

    private function topUp(Business $b, string $status): void
    {
        $u = Str::lower(Str::random(12));
        WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $b->id, 'amount_minor' => 100000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'ref-'.$u, 'reference_key' => 'bank_transfer:REF'.strtoupper($u),
            'status' => $status, 'idempotency_key' => 'k-'.$u, 'minimum_applied_minor' => 50000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $this->admin()->id,
        ]);
    }

    public function test_a_clean_payg_restaurant_is_ready_for_monthly(): void
    {
        $result = $this->toMonthly($this->paygBusiness(), $this->publishedVersion()->id);
        $this->assertTrue($result['eligible']);
        $this->assertSame([], $result['blockers']);
        $this->assertSame('payg', $result['from_model']);
    }

    public function test_every_payg_to_monthly_blocker_is_returned_together(): void
    {
        $b = $this->paygBusiness();
        $this->makeOrder($b, ['status' => 'preparing']);                                              // in progress
        $done = $this->makeOrder($b, ['status' => 'completed', 'completed_at' => $this->t0->subMinutes(2)]);   // completed, no entry yet
        BusinessWallet::withoutGlobalScopes()->create(['business_id' => $b->id, 'currency' => 'PKR', 'balance_minor' => -500, 'reserved_minor' => 300]);
        Schema::disableForeignKeyConstraints();
        DB::table('wallet_reservations')->insert(['id' => (string) Str::uuid(), 'business_id' => $b->id, 'wallet_id' => (string) Str::uuid(), 'source_type' => 'restaurant_order', 'source_id' => (string) $done->id,
            'amount_minor' => 300, 'status' => 'active', 'reserved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->topUp($b, WalletTopUp::STATUS_PENDING);
        CommercialFinanceIncident::query()->create(['business_id' => $b->id, 'kind' => CommercialFinanceIncident::KIND_NEGATIVE_BALANCE, 'opening_balance_minor' => -500,
            'opening_cause' => CommercialFinanceIncident::CAUSE_UNRESOLVED, 'detected_balance_minor' => -500, 'opened_at' => now()]);
        $b->forceFill(['is_active' => false])->save();

        $codes = $this->codes($this->toMonthly($b->fresh(), $this->publishedVersion()->id));

        foreach (['ACCOUNT_NOT_OPERATIONAL', 'IN_PROGRESS_ORDERS', 'RECENT_COMPLETED_ORDERS_UNSETTLED', 'OPEN_WALLET_HOLDS', 'PENDING_TOPUPS', 'NEGATIVE_WALLET', 'UNRESOLVED_FINANCE_INCIDENT'] as $expected) {
            $this->assertContains($expected, $codes, $expected);
        }
    }

    public function test_an_old_completed_order_or_one_with_a_settled_entry_is_not_a_blocker(): void
    {
        $b = $this->paygBusiness();
        $this->makeOrder($b, ['status' => 'completed', 'completed_at' => $this->t0->subDay()]);       // old, no entry: the billing job handles it
        $recent = $this->makeOrder($b, ['status' => 'completed', 'completed_at' => $this->t0->subMinutes(1)]);
        $this->entry($b, $recent, 'excluded', 'prepaid_source_free');
        $this->assertTrue($this->toMonthly($b, $this->publishedVersion()->id)['eligible']);
        $pendingEntry = $this->makeOrder($b, ['status' => 'completed', 'completed_at' => $this->t0->subMinutes(1)]);
        $this->entry($b, $pendingEntry, 'pending', null);
        $this->assertContains('RECENT_COMPLETED_ORDERS_UNSETTLED', $this->codes($this->toMonthly($b, $this->publishedVersion()->id)));
    }

    public function test_test_orders_never_block(): void
    {
        $b = $this->paygBusiness();
        $this->makeOrder($b, ['status' => 'preparing', 'is_test' => true]);
        $this->assertSame([], $this->toMonthly($b, $this->publishedVersion()->id)['blockers']);
    }

    public function test_an_active_purchased_addon_blocks_with_feature_and_end_date_and_an_ended_one_does_not(): void
    {
        $b = $this->paygBusiness();
        $sku = app(AddonCatalogService::class)->recordVersion('table_qr', 'Table QR', ['table_ordering'], 100000, 30, 'approved', $this->t0->subDays(40), 'TEST-ONLY', null, (string) $this->admin()->id);
        $ended = BusinessAddonPurchase::query()->create(['business_id' => $b->id, 'sku' => 'table_qr', 'catalog_version_id' => $sku->id, 'kind' => 'purchase', 'amount_minor' => 100000, 'currency' => 'PKR',
            'period_starts_at' => $this->t0->subDays(40), 'period_ends_at' => $this->t0->subDays(10), 'idempotency_key' => 'a-1', 'created_at' => now()]);
        $this->assertTrue($this->toMonthly($b, $this->publishedVersion()->id)['eligible'], 'an ended add-on period is not a blocker');

        BusinessAddonPurchase::query()->create(['business_id' => $b->id, 'sku' => 'table_qr', 'catalog_version_id' => $sku->id, 'kind' => 'renewal', 'amount_minor' => 100000, 'currency' => 'PKR',
            'period_starts_at' => $this->t0->subDays(10), 'period_ends_at' => $this->t0->addDays(20), 'idempotency_key' => 'a-2', 'created_at' => now()]);
        $result = $this->toMonthly($b, $this->publishedVersion()->id);
        $blocker = collect($result['blockers'])->firstWhere('code', 'ACTIVE_PURCHASED_ADDON');
        $this->assertNotNull($blocker);
        $this->assertFalse($result['eligible']);
        $this->assertSame(['table_ordering'], $blocker['details']['addons'][0]['features']);
        $this->assertSame($this->t0->addDays(20)->toIso8601String(), \Carbon\CarbonImmutable::parse($blocker['details']['addons'][0]['period_ends_at'])->utc()->toIso8601String());
        $this->assertNotNull($ended->id);
    }

    public function test_the_addon_rule_never_terminates_or_refunds_anything(): void
    {
        $b = $this->paygBusiness();
        $sku = app(AddonCatalogService::class)->recordVersion('table_qr', 'Table QR', ['table_ordering'], 100000, 30, 'approved', $this->t0->subDays(40), 'TEST-ONLY', null, (string) $this->admin()->id);
        BusinessAddonPurchase::query()->create(['business_id' => $b->id, 'sku' => 'table_qr', 'catalog_version_id' => $sku->id, 'kind' => 'purchase', 'amount_minor' => 100000, 'currency' => 'PKR',
            'period_starts_at' => $this->t0->subDays(5), 'period_ends_at' => $this->t0->addDays(25), 'idempotency_key' => 'a-3', 'created_at' => now()]);
        $this->expectException(\App\Domain\CommercialBilling\Transitions\TransitionException::class);
        try {
            app(\App\Domain\CommercialBilling\Transitions\ModelTransitionService::class)->switchNow($b->id, 'monthly_subscription', $this->admin()->id, 'Wants the monthly plan', 'k', $this->publishedVersion()->id);
        } finally {
            $this->assertSame(1, BusinessAddonPurchase::query()->where('business_id', $b->id)->count(), 'the purchase is untouched');
            $this->assertSame(0, \App\Models\BusinessCommercialModel::query()->where('business_id', $b->id)->count());
        }
    }

    public function test_every_monthly_to_payg_blocker_is_returned_together(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod();
        $this->makeOrder($b, ['status' => 'new']);
        $invoice = SubscriptionInvoice::create([
            'invoice_number' => 'OPS-T-'.Str::upper(Str::random(8)), 'business_id' => $b->id, 'subscription_id' => $sub->id, 'plan_version_id' => $sub->plan_version_id, 'plan_snapshot' => ['name' => 'x'],
            'amount_minor' => 500000, 'currency' => 'PKR', 'kind' => 'renewal', 'expected_period_start' => $this->t0->addDays(10), 'issued_at' => now(), 'due_at' => now()->addDays(5), 'status' => 'open', 'issue_key' => 'ik-'.Str::random(6),
        ]);
        SubscriptionPayment::create([
            'business_id' => $b->id, 'subscription_invoice_id' => $invoice->id, 'amount_minor' => 500000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'R1', 'reference_key' => 'bank_transfer:R1',
            'status' => SubscriptionPayment::PENDING, 'accepted_plan_version_id' => $invoice->plan_version_id, 'accepted_amount_minor' => 500000, 'accepted_at' => now(), 'submitted_by_id' => (string) Str::uuid(), 'submitted_at' => now(), 'idempotency_key' => (string) Str::uuid(),
        ]);
        SubscriptionPaymentException::query()->create(['business_id' => $b->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 100, 'reference_key' => 'bank_transfer:EX1', 'status' => 'open', 'reason' => 'x', 'created_by_id' => $this->admin()->id]);

        $codes = $this->codes($this->toPayg($b));

        foreach (['IN_PROGRESS_ORDERS', 'OPEN_SUBSCRIPTION_INVOICE', 'PENDING_SUBSCRIPTION_PAYMENT', 'OPEN_PAYMENT_EXCEPTION'] as $expected) {
            $this->assertContains($expected, $codes, $expected);
        }
        $this->assertNotContains('OPEN_WALLET_HOLDS', $codes, 'wallet blockers are not for monthly to PAYG');
        $this->assertNotContains('ACTIVE_PURCHASED_ADDON', $codes);
    }

    public function test_legacy_weekly_is_an_unsupported_source_and_same_model_is_a_blocker(): void
    {
        $legacy = $this->makeBusiness();
        $this->assertContains('COMMERCIAL_MODEL_UNSUPPORTED_SOURCE', $this->codes($this->toMonthly($legacy, $this->publishedVersion()->id)));
        $this->assertContains('COMMERCIAL_MODEL_UNSUPPORTED_SOURCE', $this->codes($this->toPayg($legacy)));
        $this->assertContains('ALREADY_ON_TARGET_MODEL', $this->codes($this->readiness->preview($this->paygBusiness(), 'payg')));
    }

    public function test_a_scheduled_transition_does_not_block_itself_but_blocks_a_new_one(): void
    {
        [$b] = $this->monthlyWithPeriod();
        $row = app(\App\Domain\CommercialBilling\Transitions\ModelTransitionService::class)->schedule($b->id, $this->admin()->id, 'Leaves at period end', 'sk', 'payg_terms')['transition'];

        $own = $this->toPayg($b, \Carbon\CarbonImmutable::parse($row->effective_at), $row->id);
        $this->assertTrue($own['eligible'], json_encode($own['blockers']));
        $other = $this->toPayg($b, \Carbon\CarbonImmutable::parse($row->effective_at));
        $this->assertContains('TRANSITION_PENDING', $this->codes($other));
    }

    public function test_scheduled_readiness_treats_transient_order_facts_as_advisories(): void
    {
        [$b] = $this->monthlyWithPeriod();
        $this->makeOrder($b, ['status' => 'preparing']);
        $boundary = $this->readiness->paidBoundary($b->id);
        $future = $this->toPayg($b, $boundary);
        $this->assertTrue($future['eligible'], 'in-progress orders cannot be judged days ahead');
        $this->assertSame('IN_PROGRESS_ORDERS', $future['advisories'][0]['code']);
        $this->assertContains('IN_PROGRESS_ORDERS', $this->codes($this->toPayg($b)), 'but they block an immediate switch');
    }

    public function test_scheduling_payg_to_monthly_and_a_lapsed_boundary_are_blockers(): void
    {
        $this->assertContains('SCHEDULING_NOT_SUPPORTED', $this->codes($this->readiness->preview($this->paygBusiness(), 'monthly_subscription', $this->t0->addDays(3))));
        [$b] = $this->monthlyWithPeriod($this->t0->subDays(2));
        $this->assertContains('NO_PAID_BOUNDARY', $this->codes($this->toPayg($b, $this->t0->addHour())));
    }

    public function test_readiness_is_read_only(): void
    {
        $b = $this->paygBusiness();
        $before = [DB::table('business_commercial_models')->count(), Transition::query()->count(), DB::table('commercial_audit_records')->count()];
        $this->toMonthly($b, $this->publishedVersion()->id);
        $this->assertSame($before, [DB::table('business_commercial_models')->count(), Transition::query()->count(), DB::table('commercial_audit_records')->count()]);
    }
}
