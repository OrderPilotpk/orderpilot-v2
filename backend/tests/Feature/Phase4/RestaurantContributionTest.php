<?php

namespace Tests\Feature\Phase4;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Contribution\RestaurantContributionService;
use App\Domain\CommercialBilling\Wallet\CommissionRefundService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Models\AiProviderCall;
use App\Models\AiProviderInvoiceRecord;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 4 (plan §5.5, contract §9): per-restaurant contribution = net commission − OrderPilot's ESTIMATED AI provider cost,
 * attributed by restaurant, provider, model and call time, with unresolved costs counted (never 0), wallet top-ups kept
 * apart, AI cost never on a wallet, and provider invoices compared with — not substituted for — the estimate.
 */
class RestaurantContributionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private const OCT = ['period_start' => '2026-10-01T00:00:00Z', 'period_end' => '2026-11-01T00:00:00Z'];

    private const NOV = ['period_start' => '2026-11-01T00:00:00Z', 'period_end' => '2026-12-01T00:00:00Z'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['commercial_billing.prepaid_enabled' => true]); // COMMERCIAL_PAYG_COMMISSION_V2 stays off: launch terms (5%, PKR 100 cap)
        Carbon::setTestNow('2026-10-20 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- the contribution figures -------------------------------------------------------------------------------------

    public function test_contribution_is_net_commission_minus_the_estimated_cost_of_managed_ai_calls_only(): void
    {
        $business = $this->prepaidRestaurant();
        $this->completedOrder($business, '2000.00'); // 5% of 2,000 = PKR 100 commission (exactly the PKR 100 cap)
        $at = '2026-10-15 10:00:00';
        $this->aiCall($business, ['provider_cost_usd' => '0.012345678901', 'provider_cost_pkr' => '3.456790092280', 'financial_status' => 'internal_only', 'started_at' => $at, 'input_tokens' => 1000, 'output_tokens' => 200, 'total_tokens' => 1200]);
        $this->aiCall($business, ['provider_cost_usd' => '0.5', 'provider_cost_pkr' => '140', 'financial_status' => 'calculated', 'started_at' => $at,
            'managed_service_fee_pkr' => '70', 'billable_ai_total_pkr' => '210']); // legacy mark-up: never counted
        $this->aiCall($business, ['provider_cost_usd' => '0.035714285714', 'provider_cost_pkr' => '10', 'financial_status' => 'unresolved_fee', 'started_at' => $at]); // fee unknown, cost known
        $this->aiCall($business, ['status' => 'failed', 'provider_cost_usd' => '0.001', 'provider_cost_pkr' => '0.28', 'financial_status' => 'internal_only', 'started_at' => $at]); // billed failure
        $this->aiCall($business, ['provider_cost_usd' => '0.1', 'provider_cost_pkr' => null, 'financial_status' => 'unresolved_fx', 'started_at' => $at]);
        $this->aiCall($business, ['cost_status' => 'unresolved', 'provider_cost_usd' => null, 'financial_status' => 'no_provider_cost', 'started_at' => $at]);
        $this->aiCall($business, ['cost_status' => 'no_usage', 'provider_cost_usd' => null, 'financial_status' => 'no_provider_cost', 'started_at' => $at]);
        $this->aiCall($business, ['metering_state' => 'incomplete', 'status' => 'failed', 'provider_cost_usd' => null, 'started_at' => $at]);
        $this->aiCall($business, ['provider_mode' => 'business_api', 'provider_cost_usd' => '9', 'provider_cost_pkr' => '2520', 'financial_status' => 'not_billable', 'started_at' => $at, 'input_tokens' => 50, 'output_tokens' => 5, 'total_tokens' => 55]); // restaurant-paid

        $row = $this->report(self::OCT)['rows'][0];

        $this->assertSame([10_000, 0, 10_000], [$row['commission']['payg']['gross']['minor'], $row['commission']['payg']['refunded']['minor'], $row['commission']['payg']['net']['minor']]);
        $this->assertSame('153.736790092280', $row['ai_cost']['estimated_pkr_exact'], '3.45679… + 140 + 10 + 0.28; no mark-up, no BYOK');
        $this->assertSame(15_374, $row['ai_cost']['estimated']['minor'], 'PKR 153.7368 → 15,374 paisa (half up)');
        $this->assertSame(10_000 - 15_374, $row['contribution']['minor']);
        $this->assertSame(['total' => 9, 'resolved' => 4, 'unconverted' => 1, 'unpriced' => 1, 'no_usage' => 1, 'metering_incomplete' => 1, 'restaurant_paid_byok' => 1, 'failed' => 2], $row['ai_cost']['calls']);
        $this->assertSame('0.100000000000', $row['ai_cost']['unconverted_usd_exact'], 'known in USD, not yet in PKR: shown, not costed as 0');
        $this->assertFalse($row['ai_cost']['all_captured_managed_costs_resolved']);
        $this->assertFalse($row['ai_cost']['invoice_verified'], 'resolved per call is never invoice verification');
        $this->assertFalse($row['contribution']['ai_costs_resolved'], 'a contribution with unresolved AI cost is flagged');
        $this->assertSame('payg', $row['billing_model']);
        $this->assertSame('estimated', $row['ai_cost']['basis']);
        $this->assertSame(['input' => 1000, 'output' => 200, 'total' => 1200], $row['ai_cost']['managed_tokens'], 'managed (OrderPilot-paid) calls only');
        $this->assertSame(['input' => 50, 'output' => 5, 'total' => 55], $row['ai_cost']['restaurant_paid_tokens'], 'BYOK tokens reported apart, never costed');
    }

    public function test_a_restaurant_with_ai_cost_and_no_orders_appears_with_a_negative_contribution(): void
    {
        $business = $this->prepaidRestaurant();
        $this->aiCall($business, ['provider_cost_usd' => '1', 'provider_cost_pkr' => '280', 'financial_status' => 'internal_only', 'started_at' => '2026-10-05 08:00:00']);

        $row = $this->report(self::OCT)['rows'][0];

        $this->assertSame([(string) $business->id, 0, 28_000, -28_000], [$row['business']['id'], $row['commission']['payg']['gross']['minor'], $row['ai_cost']['estimated']['minor'], $row['contribution']['minor']]);
        $this->assertTrue($row['contribution']['ai_costs_resolved']);
    }

    public function test_wallet_top_ups_are_reported_beside_the_contribution_and_never_as_revenue(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $this->completedOrder($business, '2000.00');

        $report = $this->report(self::OCT);

        $this->assertSame([50_000, 10_000, 10_000], [$report['rows'][0]['wallet_topups_received']['minor'], $report['rows'][0]['commission']['payg']['gross']['minor'], $report['rows'][0]['contribution']['minor']]);
        $this->assertSame([50_000, 10_000], [$report['totals']['wallet_topups_received']['minor'], $report['totals']['payg']['contribution']['minor']]);
    }

    public function test_a_refund_reduces_net_commission_in_the_period_it_is_posted_and_never_the_original_one(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->completedOrder($business, '2000.00');

        Carbon::setTestNow('2026-11-03 09:00:00');
        app(CommissionRefundService::class)->refund($business->id, (string) $order->id, 'incorrect_charge', 'Charged in error', 'refund-key-p4-0001', (string) $this->admin->id);

        $oct = $this->report(self::OCT)['rows'][0];
        $nov = $this->report(self::NOV)['rows'][0];
        $this->assertSame([10_000, 0, 10_000], [$oct['commission']['payg']['gross']['minor'], $oct['commission']['payg']['refunded']['minor'], $oct['commission']['payg']['net']['minor']], 'October is history: unchanged');
        $this->assertSame([0, 10_000, -10_000], [$nov['commission']['payg']['gross']['minor'], $nov['commission']['payg']['refunded']['minor'], $nov['commission']['payg']['net']['minor']]);
    }

    // ---- late resolution, history, no double counting ---------------------------------------------------------------

    public function test_a_cost_resolved_later_lands_in_the_calls_own_period_and_financializing_again_counts_nothing_twice(): void
    {
        $business = $this->prepaidRestaurant();
        $call = $this->aiCall($business, ['provider_cost_usd' => '0.25', 'provider_cost_pkr' => null, 'financial_status' => 'pending', 'started_at' => '2026-10-15 10:00:00']);
        $this->assertSame([1, 0], [$this->report(self::OCT)['rows'][0]['ai_cost']['calls']['unconverted'], $this->report(self::OCT)['rows'][0]['ai_cost']['estimated']['minor']]);

        $this->artisan('ai:financialize-provider-calls')->assertSuccessful(); // no FX snapshot yet
        $this->assertSame('unresolved_fx', $call->fresh()->financial_status);
        $this->assertSame(1, $this->report(self::OCT)['rows'][0]['ai_cost']['calls']['unconverted']);

        Carbon::setTestNow('2026-11-10 09:00:00'); // the FX rate for October is entered in November
        FxRateSnapshot::query()->create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '281.5', 'effective_from' => '2026-10-01 00:00:00', 'source' => 'manual', 'source_reference' => 'SBP 2026-10']);
        $this->artisan('ai:financialize-provider-calls')->assertSuccessful();
        $this->artisan('ai:financialize-provider-calls')->assertSuccessful(); // again: nothing changes

        $oct = $this->report(self::OCT)['rows'][0];
        $this->assertSame([1, 0, '70.375000000000', 7_038], [$oct['ai_cost']['calls']['resolved'], $oct['ai_cost']['calls']['unconverted'], $oct['ai_cost']['estimated_pkr_exact'], $oct['ai_cost']['estimated']['minor']]);
        $this->assertTrue($oct['ai_cost']['all_captured_managed_costs_resolved']);
        $this->assertSame([], $this->report(self::NOV)['rows'], 'November is unaffected by resolving an October call');
        $this->assertSame('281.500000000000', (string) $call->fresh()->financial_breakdown['fx']['rate'], 'the FX snapshot used is preserved on the call');
    }

    public function test_a_call_belongs_to_the_period_of_its_own_time_end_exclusive_with_created_at_as_fallback(): void
    {
        $business = $this->prepaidRestaurant();
        $resolved = ['provider_cost_usd' => '1', 'provider_cost_pkr' => '280', 'financial_status' => 'internal_only'];
        $this->aiCall($business, $resolved + ['started_at' => '2026-10-01 00:00:00']);   // first instant: in
        $this->aiCall($business, $resolved + ['started_at' => '2026-11-01 00:00:00']);   // end instant: out (November)
        $noStart = $this->aiCall($business, $resolved + ['started_at' => null]);
        AiProviderCall::withoutGlobalScopes()->whereKey($noStart->id)->update(['created_at' => '2026-10-31 23:59:59']); // in, by created_at

        $this->assertSame(2, $this->report(self::OCT)['rows'][0]['ai_cost']['calls']['resolved']);
        $this->assertSame(1, $this->report(self::NOV)['rows'][0]['ai_cost']['calls']['resolved']);
    }

    public function test_costs_are_broken_down_by_provider_and_model_and_never_mix_restaurants(): void
    {
        $a = $this->prepaidRestaurant();
        $b = $this->prepaidRestaurant();
        $at = '2026-10-10 10:00:00';
        $this->aiCall($a, ['provider' => 'gemini', 'actual_model' => 'gemini-3.6-flash', 'provider_cost_usd' => '0.1', 'provider_cost_pkr' => '28', 'financial_status' => 'internal_only', 'started_at' => $at]);
        $this->aiCall($a, ['provider' => 'bedrock', 'actual_model' => 'nova-lite', 'provider_cost_usd' => '0.2', 'provider_cost_pkr' => '56', 'financial_status' => 'internal_only', 'started_at' => $at]);
        $this->aiCall($b, ['provider' => 'gemini', 'actual_model' => 'gemini-3.6-flash', 'provider_cost_usd' => '1', 'provider_cost_pkr' => '280', 'financial_status' => 'internal_only', 'started_at' => $at]);

        $rowA = collect($this->report(self::OCT)['rows'])->firstWhere('business.id', (string) $a->id);
        $models = collect($rowA['ai_cost']['by_model'])->keyBy('model');
        $this->assertSame([2_800, 5_600], [$models['gemini-3.6-flash']['resolved_cost']['minor'], $models['nova-lite']['resolved_cost']['minor']]);
        $this->assertSame(['gemini', 'bedrock'], [$models['gemini-3.6-flash']['provider'], $models['nova-lite']['provider']]);
        $this->assertSame(8_400, $rowA['ai_cost']['estimated']['minor']);

        $detail = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/contribution/businesses/{$b->id}?".http_build_query(self::OCT))->assertOk()->json('data');
        $this->assertSame([(string) $b->id, 28_000], [$detail['restaurant']['business']['id'], $detail['restaurant']['ai_cost']['estimated']['minor']]);
    }

    // ---- invariants -----------------------------------------------------------------------------------------------

    public function test_ai_cost_never_touches_a_restaurant_wallet(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 10_000);
        $before = [app(WalletService::class)->summary($business->id), WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count()];
        FxRateSnapshot::query()->create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280', 'effective_from' => '2026-01-01 00:00:00', 'source' => 'manual']);
        foreach (range(1, 5) as $n) {
            $this->aiCall($business, ['provider_cost_usd' => '0.5', 'provider_cost_pkr' => null, 'financial_status' => 'pending', 'started_at' => '2026-10-15 10:00:00',
                'managed_fee_mode_snapshot' => 'global', 'managed_fee_percent_snapshot' => '20.000']); // even a legacy fee snapshot
        }

        $this->artisan('ai:financialize-provider-calls')->assertSuccessful();
        $this->report(self::OCT);

        $this->assertSame($before, [app(WalletService::class)->summary($business->id), WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count()]);
        $this->assertSame(70_000, $this->report(self::OCT)['rows'][0]['ai_cost']['estimated']['minor'], '5 × USD 0.5 × 280 — the provider cost only, not the legacy 20% fee');
    }

    public function test_only_a_superadmin_can_read_contribution_or_provider_costs(): void
    {
        $business = $this->prepaidRestaurant();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($owner)->getJson('/api/v1/superadmin/commercial-billing/contribution')->assertStatus(403);
        $this->actingAs($owner)->getJson("/api/v1/superadmin/commercial-billing/contribution/businesses/{$business->id}")->assertStatus(403);
        $this->actingAs($owner)->getJson('/api/v1/superadmin/commercial-billing/ai-provider-invoices')->assertStatus(403);
        $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/contribution?period_start=2026-10-10&period_end=2026-10-01')->assertStatus(422);
    }

    // ---- provider invoices: estimated vs invoiced ------------------------------------------------------------------

    public function test_a_provider_invoice_is_compared_with_the_estimate_and_never_replaces_it(): void
    {
        $business = $this->prepaidRestaurant();
        $at = '2026-10-12 10:00:00';
        $this->aiCall($business, ['provider' => 'gemini', 'provider_cost_usd' => '0.4', 'provider_cost_pkr' => '112', 'financial_status' => 'internal_only', 'started_at' => $at]);
        $this->aiCall($business, ['provider' => 'gemini', 'provider_cost_usd' => '0.1', 'provider_cost_pkr' => null, 'financial_status' => 'unresolved_fx', 'started_at' => $at]);
        $this->aiCall($business, ['provider' => 'gemini', 'cost_status' => 'unresolved', 'provider_cost_usd' => null, 'started_at' => $at]);
        $this->aiCall($business, ['provider' => 'gemini', 'provider_mode' => 'business_api', 'provider_cost_usd' => '5', 'provider_cost_pkr' => '1400', 'financial_status' => 'not_billable', 'started_at' => $at]);
        $this->aiCall($business, ['provider' => 'bedrock', 'provider_cost_usd' => '3', 'provider_cost_pkr' => '840', 'financial_status' => 'internal_only', 'started_at' => $at]);

        $created = $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '0.62', 'invoice_reference' => 'GCP-2026-10'] + self::OCT)->assertStatus(201)->json('data');
        $this->assertSame(['0.620000000000', '0.500000000000', '0.120000000000', 2, 1, false], [
            $created['invoiced_usd'], $created['estimated_usd'], $created['difference_usd'], $created['estimated_calls'], $created['calls_with_unknown_cost'], $created['estimate_complete'],
        ], 'managed gemini only (no BYOK, no bedrock); the unpriced call makes the estimate incomplete');

        $report = $this->report(self::OCT);
        $this->assertSame(['estimated', 11_200 + 84_000], [$report['rows'][0]['ai_cost']['basis'], $report['rows'][0]['ai_cost']['estimated']['minor']], 'the invoice does not change per-restaurant cost');
        $this->assertSame(['GCP-2026-10'], collect($report['provider_invoices'])->pluck('invoice_reference')->all());

        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '0.70', 'invoice_reference' => 'GCP-2026-10'] + self::OCT)->assertStatus(409);
        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '0.65', 'invoice_reference' => 'GCP-2026-10-R1', 'supersedes_id' => $created['id']] + self::OCT)->assertStatus(201);
        $this->assertSame(['GCP-2026-10-R1'], collect($this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/ai-provider-invoices')->assertOk()->json('data'))->pluck('invoice_reference')->all(), 'only the latest correction is current');
        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '-1', 'invoice_reference' => 'BAD-1'] + self::OCT)->assertStatus(422);

        $this->expectException(\LogicException::class);
        AiProviderInvoiceRecord::query()->firstOrFail()->update(['invoiced_amount_usd' => '0']);
    }

    // ---- review: weekly and PAYG are not combined ------------------------------------------------------------------

    /** Review P1: a weekly restaurant's fees and its waiver are shown as recorded, and it has no contribution figure. */
    public function test_a_weekly_restaurant_with_a_waiver_is_reported_apart_and_excluded_from_contribution(): void
    {
        $weekly = $this->weeklyRestaurant();
        $this->weeklyChargedEntry($weekly, 9_000, '2026-10-12 10:00:00');
        app(CommercialAdjustmentService::class)->waive($weekly->id, 2_500, 'Goodwill waiver for a service outage', ['recorded_by_id' => (string) $this->admin->id, 'idempotency_key' => 'waiver-p4-1']);
        $this->aiCall($weekly, ['provider_cost_usd' => '0.1', 'provider_cost_pkr' => '28', 'financial_status' => 'internal_only', 'started_at' => '2026-10-12 11:00:00']);
        $payg = $this->prepaidRestaurant();
        $this->completedOrder($payg, '2000.00');

        $report = $this->report(self::OCT);
        $row = collect($report['rows'])->firstWhere('business.id', (string) $weekly->id);

        $this->assertSame('weekly', $row['billing_model']);
        $this->assertSame([0, 0], [$row['commission']['payg']['gross']['minor'], $row['commission']['payg']['net']['minor']], 'nothing weekly is counted as PAYG');
        $this->assertSame([9_000, -2_500, 6_500, false], [
            $row['commission']['weekly']['accrued_gross']['minor'], $row['commission']['weekly']['adjustments_recorded']['minor'],
            $row['commission']['weekly']['accrued_after_recorded_adjustments']['minor'], $row['commission']['weekly']['statement_reconciled'],
        ]);
        $this->assertSame(['waiver' => -2_500], $row['commission']['weekly']['adjustments_by_type']);
        $this->assertSame([null, true, 'WEEKLY_BILLING_NOT_RECONCILED'], [$row['contribution']['minor'], $row['contribution']['excluded'], $row['contribution']['exclusion_reason']]);
        $this->assertSame(2_800, $row['ai_cost']['estimated']['minor'], 'its AI cost is still shown');

        $this->assertSame([1, 10_000, 10_000], [$report['totals']['payg']['restaurants'], $report['totals']['payg']['net']['minor'], $report['totals']['payg']['contribution']['minor']], 'PAYG totals hold PAYG only');
        $this->assertSame([1, 9_000, -2_500, 6_500, 2_800], [
            $report['totals']['weekly']['restaurants'], $report['totals']['weekly']['accrued_gross']['minor'], $report['totals']['weekly']['adjustments_recorded']['minor'],
            $report['totals']['weekly']['accrued_after_recorded_adjustments']['minor'], $report['totals']['weekly']['ai_cost_estimated']['minor'],
        ]);
        $this->assertSame(2_800, $report['totals']['ai_cost']['estimated']['minor']);
    }

    /** Review P1: a restaurant with both PAYG and weekly fees in the period is excluded, not netted across models. */
    public function test_a_restaurant_with_both_models_in_the_period_is_excluded_as_mixed(): void
    {
        $business = $this->prepaidRestaurant();
        $this->completedOrder($business, '2000.00');                  // PAYG wallet order
        $this->weeklyChargedEntry($business, 4_000, '2026-10-02 09:00:00'); // a weekly entry from before its conversion

        $row = $this->report(self::OCT)['rows'][0];

        $this->assertSame(['mixed', 10_000, 4_000, null, 'MIXED_BILLING_IN_PERIOD'], [
            $row['billing_model'], $row['commission']['payg']['gross']['minor'], $row['commission']['weekly']['accrued_gross']['minor'],
            $row['contribution']['minor'], $row['contribution']['exclusion_reason'],
        ]);
    }

    // ---- review: one active reconciliation per provider and period -------------------------------------------------

    public function test_a_provider_period_has_exactly_one_active_reconciliation_and_periods_never_overlap(): void
    {
        $first = $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '1.00', 'invoice_reference' => 'G-OCT-A'] + self::OCT)->assertStatus(201)->json('data');
        $this->assertSame(1, $first['revision']);

        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '2.00', 'invoice_reference' => 'G-OCT-B'] + self::OCT)
            ->assertStatus(409)->assertJsonPath('error.code', 'AI_PROVIDER_INVOICE_PERIOD_EXISTS');
        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '2.00', 'invoice_reference' => 'G-MID', 'period_start' => '2026-10-15T00:00:00Z', 'period_end' => '2026-11-15T00:00:00Z'])
            ->assertStatus(409)->assertJsonPath('error.code', 'AI_PROVIDER_INVOICE_PERIOD_OVERLAP');
        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '3.00', 'invoice_reference' => 'G-NOV'] + self::NOV)->assertStatus(201); // adjacent: fine
        $this->recordInvoice(['provider' => 'bedrock', 'invoiced_amount_usd' => '4.00', 'invoice_reference' => 'B-OCT'] + self::OCT)->assertStatus(201); // other provider: fine

        $current = collect($this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/ai-provider-invoices?'.http_build_query(self::OCT))->assertOk()->json('data'));
        $this->assertSame(['bedrock' => 1, 'gemini' => 1], $current->countBy('provider')->sortKeys()->all(), 'one active record per provider for October');
        $this->assertSame(1, AiProviderInvoiceRecord::query()->where('provider', 'gemini')->where('period_start', '2026-10-01 00:00:00')->count());
    }

    public function test_a_correction_must_be_the_next_revision_of_the_same_provider_and_period(): void
    {
        $oct = $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '1.00', 'invoice_reference' => 'G-OCT-1'] + self::OCT)->json('data');
        $nov = $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '1.00', 'invoice_reference' => 'G-NOV-1'] + self::NOV)->json('data');
        $bedrock = $this->recordInvoice(['provider' => 'bedrock', 'invoiced_amount_usd' => '1.00', 'invoice_reference' => 'B-OCT-1'] + self::OCT)->json('data');

        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '1.10', 'invoice_reference' => 'G-X-1', 'supersedes_id' => $nov['id']] + self::OCT)
            ->assertStatus(422)->assertJsonPath('error.code', 'AI_PROVIDER_INVOICE_CROSS_PERIOD_CORRECTION');
        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '1.10', 'invoice_reference' => 'G-X-2', 'supersedes_id' => $bedrock['id']] + self::OCT)
            ->assertStatus(422)->assertJsonPath('error.code', 'AI_PROVIDER_INVOICE_CROSS_PERIOD_CORRECTION');

        $r2 = $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '1.20', 'invoice_reference' => 'G-OCT-2', 'supersedes_id' => $oct['id']] + self::OCT)->assertStatus(201)->json('data');
        $this->assertSame([2, $oct['id']], [$r2['revision'], $r2['supersedes_id']]);
        $this->recordInvoice(['provider' => 'gemini', 'invoiced_amount_usd' => '1.30', 'invoice_reference' => 'G-OCT-3', 'supersedes_id' => $oct['id']] + self::OCT)
            ->assertStatus(409)->assertJsonPath('error.code', 'AI_PROVIDER_INVOICE_STALE_CORRECTION');

        $current = collect($this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/ai-provider-invoices?'.http_build_query(self::OCT))->assertOk()->json('data'))->firstWhere('provider', 'gemini');
        $this->assertSame(['G-OCT-2', 2, '1.200000000000'], [$current['invoice_reference'], $current['revision'], $current['invoiced_usd']]);
    }

    private function weeklyRestaurant(): Business
    {
        $business = Business::create([
            'name' => 'P4 Weekly '.uniqid(), 'slug' => 'p4-weekly-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        $this->assertFalse(app(BillingModeService::class)->isPrepaid($business->id));

        return $business;
    }

    /** A charged weekly-path entry (no wallet hold) for an order completed at $completedAt. */
    private function weeklyChargedEntry(Business $business, int $feeMinor, string $completedAt): void
    {
        $version = app(CommercialPricingVersionService::class)->resolve((string) $business->id, Carbon::parse($completedAt))
            ?? app(CommercialPricingVersionService::class)->create($business->id, [
                'rate_basis_points' => 200, 'billable_sources' => ['whatsapp_ai'], 'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount',
                'currency' => 'PKR', 'effective_from' => '2026-01-01 00:00:00', 'effective_until' => '2026-10-03 00:00:00',
            ]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Weekly Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'P4W-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'completed',
            'fulfillment_type' => 'pickup', 'subtotal' => '1000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '1000.00',
            'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'whatsapp_ai', 'is_test' => false,
            'placed_at' => Carbon::parse($completedAt)->subHour(), 'completed_at' => $completedAt,
        ]);
        OrderBillingEntry::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'whatsapp_ai',
            'pricing_version_id' => $version->id, 'order_value_minor' => 100_000, 'eligible_value_minor' => 100_000, 'billing_model_snapshot' => 'percentage',
            'rate_snapshot_basis_points' => 200, 'fee_amount_minor' => $feeMinor, 'currency' => 'PKR', 'billing_status' => 'charged',
            'calculation_breakdown' => [], 'finalized_at' => $completedAt,
        ]);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function report(array $period): array
    {
        $direct = app(RestaurantContributionService::class)->forPeriod(Carbon::parse($period['period_start']), Carbon::parse($period['period_end']));
        $api = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/contribution?'.http_build_query($period + ['per_page' => 100]))->assertOk()->json('data');
        $this->assertSame($direct['rows'], $api['rows'], 'the API returns exactly the service figures');
        $this->assertSame($direct['totals'], $api['totals']);

        return $api;
    }

    private function recordInvoice(array $body)
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/superadmin/commercial-billing/ai-provider-invoices', $body);
    }

    private function aiCall(Business $business, array $overrides): AiProviderCall
    {
        return AiProviderCall::withoutGlobalScopes()->create($overrides + [
            'business_id' => $business->id, 'provider' => 'gemini', 'call_type' => 'generate_content', 'provider_mode' => 'managed',
            'requested_model' => 'gemini-3.6-flash', 'status' => 'success', 'metering_state' => 'finalized', 'cost_status' => 'calculated',
        ]);
    }

    private function prepaidRestaurant(): Business
    {
        $business = Business::create([
            'name' => 'P4 '.uniqid(), 'slug' => 'p4-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        $approved = now()->subDays(60);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    /** A completed, charged WhatsApp AI order (launch terms: 5%, PKR 100 cap). Needs funds for its hold. */
    private function completedOrder(Business $business, string $items): RestaurantOrder
    {
        if (app(WalletService::class)->summary($business->id)['available_minor'] < 10_000) {
            $this->fund($business, 50_000);
        }
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'P4 Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'P4-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'confirmed',
            'fulfillment_type' => 'pickup', 'subtotal' => $items, 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => $items,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now()->subHour(),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Feast', 'unit_price' => $items, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $items]);
        app(WalletOrderLifecycle::class)->reserveForOrder($order->fresh('items'));
        $actions = app(RestaurantOrderActionService::class);
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
        $actions->complete($order->fresh());

        return $order->fresh();
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $u = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp((string) $business->id, $topUp);
    }
}
