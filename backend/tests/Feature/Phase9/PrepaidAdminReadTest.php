<?php

namespace Tests\Feature\Phase9;

use App\Domain\CommercialBilling\Admin\PrepaidAdminReadService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialFinanceIncident;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 9: the SuperAdmin PAYG read model. Every figure must equal what the canonical services and the immutable ledger say
 * (WalletService::summary / verifyIntegrity, wallet_transactions, wallet_reservations, wallet_topups); the endpoints are
 * SuperAdmin-only and READ-ONLY; one restaurant's detail never contains another's data; secrets never leave the config report.
 */
class PrepaidAdminReadTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/superadmin/commercial-billing';

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- pricing classification (review round 1) ------------------------------------------------------------------------

    public function test_no_stored_pricing_version_is_not_reported_as_unpriceable_and_matches_the_resolver(): void
    {
        $business = $this->restaurant(now()->subDays(2), name: 'No Stored');
        DB::table('business_billing_pricing_versions')->where('business_id', $business->id)->delete();
        $this->restaurant(now()->subDays(2), name: 'Stored');

        $overview = $this->read('/prepaid/overview');
        $this->assertSame(1, $overview['anomalies']['no_stored_pricing']);
        $this->assertSame(0, $overview['anomalies']['pricing_unavailable'], 'the platform terms exist, so the restaurant can be priced');
        $this->assertTrue($overview['platform_pricing']['available']);
        $platform = app(PaygPricingSettingsService::class)->effectiveAt(now());
        $this->assertSame($platform->commissionBasisPoints, $overview['platform_pricing']['commission_basis_points']);

        $detail = $this->read("/businesses/{$business->id}/prepaid-detail");
        $this->assertSame(['no_stored_pricing'], $detail['anomalies']);
        $this->assertFalse($detail['pricing']['stored_version_in_force']);
        $this->assertSame(PaygPricingResolver::SOURCE_GLOBAL, $detail['pricing']['effective']['source']);
        $this->assertFalse($detail['pricing']['effective']['stored']);
        $this->assertSame($platform->commissionBasisPoints, $detail['pricing']['effective']['rate_basis_points'], 'what the canonical resolver would charge');
        $this->assertSame([], $this->names('pricing_unavailable'));

        // The order path stores the platform terms for it, after which nothing is flagged.
        app(PaygPricingResolver::class)->versionForNewOrder($business, now());
        $this->assertSame([], $this->read("/businesses/{$business->id}/prepaid-detail")['anomalies']);
        $this->assertSame(0, $this->read('/prepaid/overview')['anomalies']['no_stored_pricing']);
    }

    public function test_pricing_is_unavailable_only_when_the_platform_terms_cannot_be_resolved(): void
    {
        $business = $this->restaurant(now()->subDays(2), name: 'Unpriceable');
        DB::table('business_billing_pricing_versions')->where('business_id', $business->id)->delete();
        $stored = $this->restaurant(now()->subDays(2), name: 'Has Stored');
        // A global version with an impossible rate (above 100%) in force: the platform terms are not usable.
        DB::table('payg_pricing_settings')->insert(['id' => (string) Str::uuid(), 'version' => 99, 'commission_basis_points' => 20_000, 'max_fee_minor' => 0, 'minimum_topup_minor' => 0, 'effective_from' => now()->subHour(), 'reason' => 'corrupt fixture', 'created_at' => now()]);

        $overview = $this->read('/prepaid/overview');
        $this->assertFalse($overview['platform_pricing']['available']);
        $this->assertSame([1, 1], [$overview['anomalies']['no_stored_pricing'], $overview['anomalies']['pricing_unavailable']]);
        $this->assertSame(['Unpriceable'], $this->names('pricing_unavailable'));
        $rows = collect($this->actingAs($this->admin)->getJson(self::BASE.'/prepaid/restaurants')->json('data'))->keyBy('name');
        $this->assertSame(['no_stored_pricing', 'pricing_unavailable'], $rows['Unpriceable']['anomalies']);
        $this->assertSame([], $rows['Has Stored']['anomalies'], 'a stored version in force still prices the restaurant');
        $this->assertSame($rows['Unpriceable']['anomalies'], $this->read("/businesses/{$business->id}/prepaid-detail")['anomalies'], 'list and detail agree');
        $this->assertSame([], $this->read("/businesses/{$stored->id}/prepaid-detail")['anomalies']);
    }

    // ---- soft-deleted restaurants (review round 1) ------------------------------------------------------------------------

    public function test_a_soft_deleted_restaurants_mismatch_is_reported_separately_and_the_cohort_counts_agree(): void
    {
        $live = $this->restaurant(now()->subDays(2), name: 'Live Tampered');
        $this->fund($live, 50_000);
        DB::table('business_wallets')->where('business_id', $live->id)->update(['balance_minor' => 49_000]);
        $gone = $this->restaurant(now()->subDays(2), name: 'Deleted Tampered');
        $this->fund($gone, 50_000);
        DB::table('business_wallets')->where('business_id', $gone->id)->update(['balance_minor' => 1]);
        $gone->delete();

        $overview = $this->read('/prepaid/overview');
        $this->assertSame(1, $overview['anomalies']['ledger_mismatch'], 'only the live PAYG cohort');
        $this->assertSame(1, $overview['anomalies']['ledger_mismatch_deleted'], 'the deleted restaurant is not hidden, just reported apart');
        $this->assertSame(['Live Tampered'], $this->names('mismatch'), 'the drill-down equals the overview count');
        $this->assertCount($overview['anomalies']['ledger_mismatch'], $this->names('mismatch'));
        $this->assertSame([(string) $gone->id], app(PrepaidAdminReadService::class)->mismatchedBusinessIds(null, true));
        $this->assertSame([(string) $live->id], app(PrepaidAdminReadService::class)->mismatchedBusinessIds());
        // The detail still explains the deleted restaurant on direct drill-down.
        $this->assertFalse($this->read("/businesses/{$gone->id}/prepaid-detail")['ledger']['matches_wallet']);
    }

    /** @return list<string> */
    private function names(string $cohort): array
    {
        return collect($this->actingAs($this->admin)->getJson(self::BASE."/prepaid/restaurants?cohort={$cohort}")->json('data'))->pluck('name')->all();
    }

    // ---- authorization ------------------------------------------------------------------------------------------------

    public function test_only_a_superadmin_can_read_and_nothing_can_be_written_through_these_endpoints(): void
    {
        $business = $this->restaurant(now()->addDays(3));
        $owner = $this->member($business, 'owner');
        $paths = ['/prepaid/overview', '/prepaid/restaurants', '/prepaid/config', "/businesses/{$business->id}/prepaid-detail"];

        foreach ($paths as $path) {
            $this->actingAs($this->admin)->getJson(self::BASE.$path)->assertOk();
            foreach ([$owner, $this->member($business, 'manager'), $this->member($business, 'operator'), User::factory()->create()] as $user) {
                $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->getJson(self::BASE.$path)->assertForbidden();
            }
            foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $verb) {
                $this->actingAs($this->admin)->{$verb}(self::BASE.$path, [])->assertStatus(405);
            }
        }
        $this->app['auth']->forgetGuards();
        foreach ($paths as $path) {
            $this->getJson(self::BASE.$path)->assertUnauthorized();
        }
    }

    public function test_incident_mutations_are_superadmin_only_and_anonymous_is_refused(): void
    {
        $business = $this->restaurant(now()->subDays(5));
        $incident = $this->incident($business);
        $owner = $this->member($business, 'owner');

        foreach (['acknowledge' => ['note' => 'Called the owner'], 'resolve' => ['reason' => 'Covered by the owner']] as $action => $body) {
            $this->actingAs($owner)->postJson(self::BASE."/finance-incidents/{$incident->id}/{$action}", $body)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->postJson(self::BASE."/finance-incidents/{$incident->id}/acknowledge", ['note' => 'x anonymous'])->assertUnauthorized();
        $this->assertSame('open', $incident->fresh()->status());
    }

    // ---- overview ------------------------------------------------------------------------------------------------------

    public function test_the_overview_counts_every_cohort_from_the_wallet_and_ledger_rows(): void
    {
        config(['commercial_billing.access_lifecycle.mode' => 'observe']); // record states and incidents, restrict nothing
        $trial = $this->restaurant(now()->addDays(3));
        $this->fund($trial, 50_000);
        $unfunded = $this->restaurant(now()->subDays(5));
        $this->claim($unfunded, 100_000);                                  // pending: not funds
        $negative = $this->restaurant(now()->subDays(5));
        $this->goNegative($negative, 50_000, 30_000);
        $suspended = $this->restaurant(now()->subDays(5), active: false);
        $this->fund($suspended, 20_000);
        $unpriced = $this->restaurant(now()->subDays(5));
        DB::table('business_billing_pricing_versions')->where('business_id', $unpriced->id)->delete();
        $tampered = $this->restaurant(now()->subDays(5));
        $this->fund($tampered, 50_000);
        DB::table('business_wallets')->where('business_id', $tampered->id)->update(['balance_minor' => DB::raw('balance_minor + 100')]);
        $this->restaurant(now()->subDays(5))->delete();                    // soft-deleted: not in the cohort
        Business::create(['name' => 'Weekly', 'slug' => 'weekly-'.uniqid(), 'type' => 'restaurant', 'is_active' => true, 'approval_status' => 'approved']);

        $data = $this->read('/prepaid/overview');

        $this->assertSame(6, $data['cohorts']['payg_total']);
        $this->assertSame(1, $data['cohorts']['legacy_weekly']);
        $this->assertSame([1, 5, 0], [$data['cohorts']['trial_active'], $data['cohorts']['trial_ended'], $data['cohorts']['no_trial_dates']]);
        $this->assertSame(3, $data['cohorts']['no_available_after_trial'], 'unfunded, negative and unpriced (a pending claim is not funds)');
        $this->assertSame([1, -30_000], [$data['wallet_health']['negative_count'], $data['wallet_health']['negative_total_minor']]);
        $this->assertSame(1, $data['cohorts']['suspended']);
        $this->assertSame(['no_stored_pricing' => 1, 'pricing_unavailable' => 0, 'ledger_mismatch' => 1, 'ledger_mismatch_deleted' => 0, 'negative_balance' => 1, 'suspended_but_funded' => 1, 'expired_addons' => 0], $data['anomalies']);
        $this->assertSame(['open' => 1, 'acknowledged' => 0, 'cleared_unresolved' => 0, 'resolved' => 0, 'outstanding' => 1], $data['incidents']);
        $this->assertSame([1, 100_000], [$data['topups_pending']['count'], $data['topups_pending']['total_minor']]);
        $this->assertSame(['mode' => 'observe', 'tracking' => true, 'enforcing' => false, 'grace_configured' => false], $data['lifecycle']);
        $this->assertSame(1, $data['access_states_recorded']['grace']);
        $this->assertSame(0, $data['access_states_recorded']['paused']);
        $this->assertSame(6, array_sum($data['access_states_recorded']), 'recorded + not tracked = every PAYG restaurant');
    }

    public function test_with_the_lifecycle_off_nothing_is_tracked_and_the_overview_says_so(): void
    {
        $this->goNegative($this->restaurant(now()->subDays(5)), 50_000, 30_000);
        $data = $this->read('/prepaid/overview');
        $this->assertSame(['mode' => 'off', 'tracking' => false, 'enforcing' => false, 'grace_configured' => false], $data['lifecycle']);
        $this->assertSame(['healthy' => 0, 'grace' => 0, 'paused' => 0, 'not_tracked' => 1], $data['access_states_recorded']);
        $this->assertSame(0, $data['incidents']['outstanding']);
        $this->assertSame(1, $data['wallet_health']['negative_count'], 'the wallet fact is reported even when no incident is tracked');
    }

    // ---- restaurant list --------------------------------------------------------------------------------------------------

    public function test_every_listed_figure_equals_the_canonical_wallet_summary(): void
    {
        $a = $this->restaurant(now()->subDays(5), name: 'Alpha Kitchen');
        $this->fund($a, 50_000);
        $this->hold($a, 2_000);
        $b = $this->restaurant(now()->addDays(2), name: 'Beta Grill');
        $this->fund($b, 80_000);
        $c = $this->restaurant(now()->subDays(1), name: 'Gamma Cafe');

        $rows = collect($this->read('/prepaid/restaurants'));
        $this->assertCount(3, $rows);
        foreach ([$a, $b, $c] as $business) {
            $row = $rows->firstWhere('id', (string) $business->id);
            $summary = app(WalletService::class)->summary((string) $business->id);
            $this->assertSame(
                [$summary['balance_minor'], $summary['reserved_minor'], $summary['available_minor']],
                [$row['wallet']['balance_minor'], $row['wallet']['reserved_minor'], $row['wallet']['available_minor']],
                $business->name,
            );
        }
        $alpha = $rows->firstWhere('name', 'Alpha Kitchen');
        $this->assertSame([48_000, 'ended', 500], [$alpha['wallet']['available_minor'], $alpha['trial']['state'], $alpha['commission']['current_basis_points']]);
        $beta = $rows->firstWhere('name', 'Beta Grill');
        $this->assertSame(['active', 0, 500], [$beta['trial']['state'], $beta['commission']['current_basis_points'], $beta['commission']['after_trial_basis_points']], 'the trial 0% and the paid rate are separate fields');
    }

    public function test_filters_search_sort_and_pagination_are_exact(): void
    {
        $trial = $this->restaurant(now()->addDays(3), name: 'Trial House');
        $this->fund($trial, 10_000);
        $empty = $this->restaurant(now()->subDays(2), name: 'Empty Plate');
        $negative = $this->restaurant(now()->subDays(2), name: 'Debt_Diner 100%');
        $this->goNegative($negative, 50_000, 30_000);
        $suspended = $this->restaurant(now()->subDays(2), name: 'Closed Corner', active: false);
        $this->fund($suspended, 5_000);
        $names = fn (string $query) => collect($this->actingAs($this->admin)->getJson(self::BASE."/prepaid/restaurants?{$query}")->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['Trial House'], $names('cohort=trial'));
        $this->assertSame(['Closed Corner', 'Debt_Diner 100%', 'Empty Plate'], $names('cohort=post_trial'));
        $this->assertSame(['Debt_Diner 100%', 'Empty Plate'], $names('cohort=no_available'));
        $this->assertSame(['Debt_Diner 100%'], $names('cohort=negative'));
        $this->assertSame(['Closed Corner'], $names('cohort=suspended'));
        $this->assertSame([], $names('cohort=grace'), 'nothing is recorded as grace while the lifecycle is off');
        $this->assertSame(['Debt_Diner 100%'], $names('search='.urlencode('t_d')));
        // Wildcards are literal: unescaped, a lone '_' or '%' would match all four restaurants.
        $this->assertSame(['Debt_Diner 100%'], $names('search='.urlencode('_')), 'an underscore is a literal character, not a wildcard');
        $this->assertSame(['Debt_Diner 100%'], $names('search='.urlencode('%')), 'a percent sign is a literal character, not a wildcard');
        $this->assertSame(['Debt_Diner 100%'], $names('search='.urlencode('100%')));
        $this->assertSame(['Empty Plate'], $names('search=EMPTY'));

        $byBalance = $this->actingAs($this->admin)->getJson(self::BASE.'/prepaid/restaurants?sort=balance&direction=desc')->json('data');
        $this->assertSame([10_000, 5_000, 0, -30_000], array_column(array_column($byBalance, 'wallet'), 'balance_minor'));
        $page = $this->actingAs($this->admin)->getJson(self::BASE.'/prepaid/restaurants?per_page=2&page=2&sort=name')->assertOk();
        $this->assertSame([4, 2, 2, 2], [$page->json('meta.total'), $page->json('meta.last_page'), $page->json('meta.current_page'), count($page->json('data'))]);
        foreach (['cohort=everything', 'sort=revenue', 'direction=sideways', 'per_page=51', 'per_page=0', 'page=0'] as $bad) {
            $this->actingAs($this->admin)->getJson(self::BASE."/prepaid/restaurants?{$bad}")->assertStatus(422);
        }
    }

    public function test_incident_mismatch_and_pricing_filters_find_exactly_the_affected_restaurants(): void
    {
        config(['commercial_billing.access_lifecycle.mode' => 'observe']);
        $negative = $this->restaurant(now()->subDays(2), name: 'With Incident');
        $this->goNegative($negative, 50_000, 30_000);
        $tampered = $this->restaurant(now()->subDays(2), name: 'Tampered');
        $this->fund($tampered, 50_000);
        DB::table('business_wallets')->where('business_id', $tampered->id)->update(['reserved_minor' => 700]);
        $unpriced = $this->restaurant(now()->subDays(2), name: 'No Pricing');
        DB::table('business_billing_pricing_versions')->where('business_id', $unpriced->id)->delete();
        $this->restaurant(now()->subDays(2), name: 'Clean');
        $names = fn (string $cohort) => collect($this->actingAs($this->admin)->getJson(self::BASE."/prepaid/restaurants?cohort={$cohort}")->json('data'))->pluck('name')->all();

        $this->assertSame(['With Incident'], $names('incident'));
        $this->assertSame(['Tampered'], $names('mismatch'));
        $this->assertSame(['No Pricing'], $names('no_stored_pricing'));
        $this->assertSame(['With Incident'], $names('grace'), 'the recorded commercial access state');
        $rows = collect($this->actingAs($this->admin)->getJson(self::BASE.'/prepaid/restaurants')->json('data'))->keyBy('name');
        $this->assertSame(['negative_balance', 'outstanding_incident'], $rows['With Incident']['anomalies']);
        $this->assertSame(['ledger_mismatch'], $rows['Tampered']['anomalies']);
        $this->assertSame(['no_stored_pricing'], $rows['No Pricing']['anomalies']);
        $this->assertSame([], $rows['Clean']['anomalies']);
        $this->assertSame(['open', 'grace'], [$rows['With Incident']['incident']['status'], $rows['With Incident']['access']['state']]);
        foreach (['With Incident' => $negative, 'Tampered' => $tampered, 'No Pricing' => $unpriced] as $name => $business) {
            $this->assertSame($rows[$name]['anomalies'], $this->read("/businesses/{$business->id}/prepaid-detail")['anomalies'], "{$name}: the list and the detail agree");
        }
    }

    // ---- one restaurant, explained from the ledger -------------------------------------------------------------------------

    public function test_the_detail_explains_the_wallet_from_the_immutable_ledger(): void
    {
        $business = $this->restaurant(now()->subDays(5));
        $this->fund($business, 50_000);
        $wallet = app(WalletService::class);
        $order = $this->order($business);
        $wallet->reserve($business->id, 3_000, WalletService::SOURCE_ORDER, (string) $order->id, 'h1');
        $debit = $wallet->settle($business->id, WalletService::SOURCE_ORDER, (string) $order->id, 3_000, 's1')['transaction'];
        $wallet->reverse($business->id, (string) $debit->id, 'incorrect charge', 'r1');
        $open = $this->order($business);
        $wallet->reserve($business->id, 2_000, WalletService::SOURCE_ORDER, (string) $open->id, 'h2');
        $this->claim($business, 70_000);
        $this->claim($business, 10_000, WalletTopUp::STATUS_REJECTED);

        $data = $this->read("/businesses/{$business->id}/prepaid-detail");

        $summary = $wallet->summary((string) $business->id);
        $this->assertSame($summary, $data['wallet']);
        $this->assertSame([50_000, 2_000, 48_000], [$summary['balance_minor'], $summary['reserved_minor'], $summary['available_minor']]);
        $ledger = $data['ledger'];
        $this->assertSame(['topup_credits_minor' => 50_000, 'topup_reversals_minor' => 0, 'commission_debits_minor' => 3_000, 'commission_refunds_minor' => 3_000, 'addon_debits_minor' => 0, 'addon_refunds_minor' => 0], $ledger['breakdown']);
        $this->assertSame([50_000, 2_000, true, true], [$ledger['derived_balance_minor'], $ledger['derived_reserved_minor'], $ledger['matches_wallet'], $ledger['integrity']['ok']]);
        $this->assertSame(['count' => 1, 'total_minor' => 2_000], $ledger['active_holds']);
        $this->assertSame(
            $ledger['breakdown']['topup_credits_minor'] - $ledger['breakdown']['topup_reversals_minor'] - $ledger['breakdown']['commission_debits_minor'] + $ledger['breakdown']['commission_refunds_minor'] - $ledger['breakdown']['addon_debits_minor'] + $ledger['breakdown']['addon_refunds_minor'],
            $ledger['derived_balance_minor'],
            'the category breakdown adds up to the ledger total',
        );
        $this->assertSame(WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count(), $ledger['entries']);
        $this->assertSame([1, 70_000, 1, 1], [$data['topups']['pending']['count'], $data['topups']['pending']['total_minor'], $data['topups']['rejected']['count'], $data['topups']['verified']['count']]);
        $this->assertSame(500, $data['commission']['current']['rate_basis_points']);
        $this->assertNull($data['commission']['after_trial']);
        $this->assertSame([true, 'ended'], [$data['is_prepaid'], $data['trial']['state']]);
    }

    public function test_a_tampered_wallet_is_surfaced_not_hidden_and_the_list_aggregate_agrees_with_verify_integrity(): void
    {
        $wallet = app(WalletService::class);
        $clean = $this->restaurant(now()->subDays(2));
        $this->fund($clean, 50_000);
        $balance = $this->restaurant(now()->subDays(2));
        $this->fund($balance, 50_000);
        $reserved = $this->restaurant(now()->subDays(2));
        $this->fund($reserved, 50_000);
        $this->hold($reserved, 1_000);
        $holds = $this->restaurant(now()->subDays(2));
        $this->fund($holds, 50_000);
        $this->hold($holds, 1_000);
        DB::table('business_wallets')->where('business_id', $balance->id)->update(['balance_minor' => 49_999]);
        DB::table('business_wallets')->where('business_id', $reserved->id)->update(['reserved_minor' => 1_001]);
        DB::table('wallet_reservations')->where('business_id', $holds->id)->update(['amount_minor' => 900]);

        $expected = collect([$clean, $balance, $reserved, $holds])->filter(fn (Business $b) => ! $wallet->verifyIntegrity((string) $b->id)['ok'])->map(fn (Business $b) => (string) $b->id)->sort()->values()->all();
        $actual = collect(app(PrepaidAdminReadService::class)->mismatchedBusinessIds())->sort()->values()->all();
        $this->assertSame($expected, $actual, 'the aggregate applies the same invariants as WalletService::verifyIntegrity');
        $this->assertCount(3, $actual);
        $this->assertNotContains((string) $clean->id, $actual);

        $detail = $this->read("/businesses/{$balance->id}/prepaid-detail")['ledger'];
        $this->assertFalse($detail['integrity']['ok']);
        $this->assertFalse($detail['matches_wallet']);
        $this->assertSame(50_000, $detail['derived_balance_minor'], 'the ledger still says 50,000; the wallet row was altered');
        $this->assertSame(['ledger_mismatch'], $this->read("/businesses/{$balance->id}/prepaid-detail")['anomalies'], 'the detail and the list name the same anomaly');
        $this->assertSame([], $this->read("/businesses/{$clean->id}/prepaid-detail")['anomalies']);
        $this->assertSame(3, $this->read('/prepaid/overview')['anomalies']['ledger_mismatch']);
    }

    public function test_one_restaurants_detail_never_contains_anothers_data(): void
    {
        $mine = $this->restaurant(now()->subDays(2), name: 'Mine');
        $this->fund($mine, 11_111);
        $this->claim($mine, 22_222);
        $theirs = $this->restaurant(now()->subDays(2), name: 'Theirs');
        $this->fund($theirs, 99_999);
        $this->claim($theirs, 88_888);

        $detail = $this->read("/businesses/{$mine->id}/prepaid-detail");
        $this->assertSame([11_111, 22_222], [$detail['wallet']['balance_minor'], $detail['topups']['pending']['total_minor']]);
        $this->assertSame($mine->id, $detail['business']['id']);
        $encoded = json_encode($detail);
        foreach (['99999', '88888', 'Theirs', (string) $theirs->id] as $foreign) {
            $this->assertStringNotContainsString($foreign, $encoded);
        }
        $this->actingAs($this->admin)->getJson(self::BASE.'/businesses/'.Str::uuid().'/prepaid-detail')->assertNotFound();
        $this->actingAs($this->admin)->getJson(self::BASE.'/businesses/not-a-uuid/prepaid-detail')->assertNotFound();
    }

    public function test_a_suspended_restaurants_detail_shows_why_and_a_weekly_restaurant_is_not_reported_as_payg(): void
    {
        $suspended = $this->restaurant(now()->subDays(2), active: false);
        $suspended->forceFill(['metadata' => ['suspension_reason' => 'Fraud review', 'suspension_notes' => 'Chargeback', 'suspended_at' => '2026-11-30T10:00:00+00:00']])->save();
        $detail = $this->read("/businesses/{$suspended->id}/prepaid-detail");
        $this->assertSame([false, 'Fraud review', 'Chargeback'], [$detail['business']['is_active'], $detail['business']['suspension']['reason'], $detail['business']['suspension']['notes']]);

        $weekly = Business::create(['name' => 'Weekly', 'slug' => 'weekly-'.uniqid(), 'type' => 'restaurant', 'is_active' => true, 'approval_status' => 'approved']);
        $this->assertSame([false, 'legacy_weekly'], [$this->read("/businesses/{$weekly->id}/prepaid-detail")['is_prepaid'], $this->read("/businesses/{$weekly->id}/prepaid-detail")['billing_mode']]);
    }

    public function test_reading_changes_nothing(): void
    {
        $business = $this->restaurant(now()->subDays(2));
        $this->fund($business, 50_000);
        $this->goNegative($this->restaurant(now()->subDays(2)), 50_000, 30_000);
        $before = [WalletTransaction::withoutGlobalScopes()->count(), DB::table('business_wallets')->get()->toArray(), CommercialFinanceIncident::count(), DB::table('commercial_audit_records')->count()];

        foreach (['/prepaid/overview', '/prepaid/restaurants', '/prepaid/config', "/businesses/{$business->id}/prepaid-detail"] as $path) {
            $this->actingAs($this->admin)->getJson(self::BASE.$path)->assertOk();
        }

        $this->assertEquals($before, [WalletTransaction::withoutGlobalScopes()->count(), DB::table('business_wallets')->get()->toArray(), CommercialFinanceIncident::count(), DB::table('commercial_audit_records')->count()]);
    }

    // ---- configuration and catalog visibility -------------------------------------------------------------------------------

    public function test_the_config_report_shows_flags_off_by_default_never_invents_a_grace_length_and_leaks_no_secret(): void
    {
        config(['services.meta.app_secret' => 'SECRET-APP-VALUE-123', 'services.meta.system_user_token' => 'TOKEN-VALUE-456', 'services.meta.webhook_verify_token' => 'VERIFY-789']);
        config(['commercial_billing.prepaid_enabled' => false, 'commercial_billing.payg_commission_v2' => false]);
        $data = $this->read('/prepaid/config');
        $items = collect($data['items'])->keyBy('key');

        foreach (['COMMERCIAL_PAYG_COMMISSION_V2', 'COMMERCIAL_ADDON_PURCHASES_ENABLED', 'META_BILLING_CAPTURE_ENABLED', 'COMMERCIAL_PREPAID_BILLING_ENABLED'] as $flag) {
            $this->assertSame(['switch', false, 'off'], [$items[$flag]['kind'], $items[$flag]['value'], $items[$flag]['state']], $flag);
        }
        $this->assertSame(['off', 'off'], [$items['COMMERCIAL_ACCESS_LIFECYCLE_MODE']['value'], $items['COMMERCIAL_ACCESS_LIFECYCLE_MODE']['state']]);
        $this->assertSame([null, 'not_configured'], [$items['COMMERCIAL_ACCESS_GRACE_HOURS']['value'], $items['COMMERCIAL_ACCESS_GRACE_HOURS']['state']]);
        $this->assertSame(['open', 'closed'], [$items['COMMERCIAL_ACCESS_GRACE_WEB']['value'], $items['COMMERCIAL_ACCESS_PAUSED_WEB']['value']]);
        $this->assertSame(['not_implemented', 'not_implemented', 0, 0], [$data['facts']['meta_pass_through'], $data['facts']['automatic_addon_renewal'], $data['facts']['addon_catalog_versions'], $data['facts']['addon_skus_sellable_now']]);
        $this->assertStringContainsString('not an approved policy', $items['COMMERCIAL_ACCESS_GRACE_HOURS']['note']);

        $encoded = json_encode($data);
        foreach (['SECRET-APP-VALUE-123', 'TOKEN-VALUE-456', 'VERIFY-789', 'app_secret', 'system_user_token', 'webhook_verify_token'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }

        config(['commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => 72]); // TEST value
        $this->assertSame([72, 'enforce'], [collect($this->read('/prepaid/config')['items'])->firstWhere('key', 'COMMERCIAL_ACCESS_GRACE_HOURS')['value'], collect($this->read('/prepaid/config')['items'])->firstWhere('key', 'COMMERCIAL_ACCESS_LIFECYCLE_MODE')['value']]);
    }

    public function test_the_catalog_lists_every_recorded_version_newest_first_without_inventing_any(): void
    {
        $this->assertSame([], $this->read('/addon-catalog')['versions'], 'nothing is seeded');
        $catalog = app(AddonCatalogService::class);
        $catalog->recordVersion('qr_pro_test', 'QR Pro (TEST ONLY)', ['table_ordering'], 99_900, 30, 'approved', now()->subDay(), 'TEST-ONLY', null, (string) $this->admin->id);
        $catalog->recordVersion('qr_pro_test', 'QR Pro (TEST ONLY)', ['table_ordering', 'voice_ordering'], 120_000, 30, 'approved', now(), 'TEST-ONLY-2', null, (string) $this->admin->id);

        $data = $this->read('/addon-catalog');
        $this->assertSame([2, 1], array_column($data['versions'], 'version'));
        $this->assertSame([120_000, 99_900], array_column($data['versions'], 'price_minor'));
        $this->assertCount(1, $data['skus'], 'the current-version list is unchanged');
        $this->assertFalse($data['skus'][0]['sellable'], 'purchases are disabled, so nothing is sellable');
        $this->assertFalse($data['addon_purchases_enabled']);
    }

    // --------------------------------------------------------------------------------------------------------------

    private function restaurant(\DateTimeInterface $trialEndsAt, bool $active = true, ?string $name = null): Business
    {
        $business = Business::create([
            'name' => $name ?? 'Phase9 Kitchen '.++$this->seq, 'slug' => 'phase9-'.++$this->seq.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => $active, 'approval_status' => 'approved',
        ]);
        $end = Carbon::instance($trialEndsAt);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $end->copy()->subDays(14), $end));
        $business->forceFill(['trial_started_at' => $end->copy()->subDays(14), 'trial_ends_at' => $end])->save();

        return $business->fresh();
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function order(Business $business): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'C', 'phone' => '+92300'.random_int(1000000, 9999999)]);

        return RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'P9-'.Str::upper(Str::random(6)), 'customer_id' => $customer->id, 'status' => 'confirmed',
            'fulfillment_type' => 'pickup', 'subtotal' => '1000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '1000.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(),
        ]);
    }

    private function hold(Business $business, int $amount): void
    {
        app(WalletService::class)->reserve($business->id, $amount, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'hold-'.Str::random(8));
    }

    /** @return array<string, mixed> */
    private function read(string $path): array
    {
        return $this->actingAs($this->admin)->getJson(self::BASE.$path)->assertOk()->json('data');
    }

    private function topUpRow(Business $business, int $amountMinor, string $status): WalletTopUp
    {
        $u = Str::lower(Str::random(12));

        return WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'ref-'.$u,
            'reference_key' => 'bank_transfer:REF'.strtoupper($u), 'status' => $status, 'idempotency_key' => 'k-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id,
            ...($status === WalletTopUp::STATUS_VERIFIED ? ['verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id] : []),
        ]);
    }

    private function claim(Business $business, int $amountMinor, string $status = WalletTopUp::STATUS_PENDING): void
    {
        $this->topUpRow($business, $amountMinor, $status);
    }

    private function fund(Business $business, int $amountMinor): WalletTransaction
    {
        return app(WalletService::class)->creditVerifiedTopUp($business->id, $this->topUpRow($business, $amountMinor, WalletTopUp::STATUS_VERIFIED))['transaction'];
    }

    /** Funds, spends (ledger hold + settle) and recalls the top-up, so the balance is below zero by the spent amount. */
    private function goNegative(Business $business, int $fund, int $spend): void
    {
        $credit = $this->fund($business, $fund);
        $wallet = app(WalletService::class);
        $source = (string) Str::uuid();
        $wallet->reserve($business->id, $spend, WalletService::SOURCE_ORDER, $source, 'neg-hold-'.$source);
        $wallet->settle($business->id, WalletService::SOURCE_ORDER, $source, $spend, 'neg-settle-'.$source);
        $wallet->reverseTopUpCredit($business->id, WalletTopUp::withoutGlobalScopes()->findOrFail($credit->source_id), 'bank recall', (string) $this->admin->id);
    }

    private function incident(Business $business): CommercialFinanceIncident
    {
        config(['commercial_billing.access_lifecycle.mode' => 'observe']);
        $this->goNegative($business, 50_000, 30_000);

        return CommercialFinanceIncident::query()->where('business_id', $business->id)->sole();
    }
}
