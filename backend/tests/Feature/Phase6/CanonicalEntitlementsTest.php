<?php

namespace Tests\Feature\Phase6;

use App\Domain\AI\Services\EffectiveCapabilitiesResolver;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Entitlements\AddonPurchaseService;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\AddonCatalogVersion;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\BusinessMember;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Phase 6: one canonical entitlement decision for every feature (contract §2, S-5, E-1..E-9), PAYG core features independent of
 * plans and subscriptions, the immutable 14-day trial, unfinished features never enabled, add-on foundation with purchases
 * disabled, and no wallet debit for trial, core or unapproved add-ons. Legacy weekly restaurants keep their plan semantics.
 */
class CanonicalEntitlementsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private EntitlementResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->seed(PlanSeeder::class);
        config(['commercial_billing.prepaid_enabled' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        $this->resolver = app(EntitlementResolver::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- PAYG core: no plan, no subscription tier, no expiry --------------------------------------------------------

    public function test_a_payg_restaurant_approved_on_the_starter_plan_gets_every_implemented_feature_as_core(): void
    {
        config(['services.baileys.requires_opt_in' => true]);   // production rule: WhatsApp Web is opt-in
        $this->postJson('/api/v1/auth/signup', ['name' => 'Owner', 'email' => 'p6owner@example.com', 'password' => 'Password123!', 'business_name' => 'P6 Starter',
            'business_type' => 'restaurant', 'address' => 'Plot 1, Saddar, Karachi', 'phone' => '+923001112299'])->assertStatus(201);
        $business = Business::where('name', 'P6 Starter')->firstOrFail();
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", ['plan_id' => 'starter'])->assertOk();
        $business->refresh();
        $this->assertSame('plan-starter', Subscription::where('business_id', $business->id)->value('plan_id'), 'the compatibility row names Starter, which has no AI');
        $this->assertFalse((bool) Subscription::where('business_id', $business->id)->first()->plan->hasFeature('ai_bot'));

        $states = array_map(fn (Entitlement $e) => $e->state, $this->resolver->forBusiness($business));

        $expected = array_combine(FeatureCatalog::keys(), array_map(fn ($f) => match ($f) {
            'broadcast' => 'unavailable',
            'baileys_gateway' => 'not_purchased',   // WhatsApp Web is opt-in: only a SuperAdmin switch-on grants it
            default => 'core',
        }, FeatureCatalog::keys()));
        $this->assertSame($expected, $states, 'core even though the plan says otherwise');
        $this->assertFalse($business->hasFeature('baileys_gateway'), 'Meta is the default; WhatsApp Web is off until a SuperAdmin enables it');
        $this->assertTrue($business->hasFeature('ai_bot'));
        $this->assertFalse($business->hasFeature('broadcast'), 'unfinished: never enabled, not even by the trial');
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'no wallet effect for trial or core');
    }

    public function test_payg_whatsapp_ai_does_not_depend_on_a_subscription_tier_or_its_expiry(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 3);
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['ai_active' => true])])->save();
        Subscription::create(['business_id' => $business->id, 'plan_id' => 'plan-starter', 'status' => 'expired', 'billing_cycle' => 'monthly', 'amount' => 0, 'currency' => 'PKR',
            'starts_at' => now()->subDays(40), 'current_period_ends_at' => now()->subDays(10)]);

        $this->assertTrue($business->fresh()->isAiEnabled(), 'trial: an expired Starter record no longer pauses the bot');

        Carbon::setTestNow(now()->addDays(12)); // trial over
        $business = $business->fresh();
        $this->assertSame(Entitlement::CORE, $this->resolver->resolve($business, 'ai_bot')->state);
        $this->assertFalse($business->isAiEnabled(), 'after the trial only the wallet admission floor pauses new paid AI orders');
        $this->assertSame('PREPAID_TOP_UP_REQUIRED', $this->workspace($business)['ai_disabled_reason'] ?? null);
        $this->fund($business, 50_000);
        $this->assertTrue($business->fresh()->isAiEnabled(), 'funded: the bot takes new orders, whatever the old subscription says');
    }

    public function test_the_trial_is_end_exclusive_and_only_covers_an_approved_sellable_addon(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 0);
        $end = $business->trial_ends_at->copy();
        $this->assertSame(14, (int) $business->trial_started_at->diffInDays($end));

        // No sellable SKU: the add-on candidate is core on both sides of the boundary.
        Carbon::setTestNow($end->copy()->subSecond());
        $this->assertSame(Entitlement::CORE, $this->resolver->resolve($business->fresh(), 'table_ordering')->state);
        Carbon::setTestNow($end);
        $this->assertSame(Entitlement::CORE, $this->resolver->resolve($business->fresh(), 'table_ordering')->state);

        // An approved SKU, sales enabled: trial up to the last second, not purchased from the end instant on.
        config(['commercial_billing.addon_purchases_enabled' => true]);
        $this->approvedSku('table_qr', ['table_ordering'], 99_900, 30, $end->copy()->subDays(20));
        Carbon::setTestNow($end->copy()->subSecond());
        $trial = $this->resolver->resolve($business->fresh(), 'table_ordering');
        $this->assertSame([Entitlement::TRIAL, 'table_qr', $end->toIso8601String()], [$trial->state, $trial->addonSku, $trial->endsAt]);
        Carbon::setTestNow($end);
        $this->assertSame([Entitlement::NOT_PURCHASED, 'ADDON_NOT_PURCHASED'], [$this->resolver->resolve($business->fresh(), 'table_ordering')->state, $this->resolver->resolve($business->fresh(), 'table_ordering')->reasonCode]);
        $this->assertSame(Entitlement::CORE, $this->resolver->resolve($business->fresh(), 'voice_ordering')->state, 'a candidate no sellable SKU covers stays core');
        $this->assertEquals($end, $business->fresh()->trial_ends_at, 'the trial is never extended or changed');
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'the trial entitlement never debits');
    }

    // ---- precedence: account, unavailable, admin denial ------------------------------------------------------------

    public function test_an_explicit_admin_switch_off_denies_everywhere_and_a_force_on_never_enables_an_unfinished_feature(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 3);
        $business->setFeatureOverride('order_placement', false, 'Fraud review');
        $business->setFeatureOverride('broadcast', true, 'Try it');
        $business = $business->fresh();

        $this->assertSame([Entitlement::ADMINISTRATIVELY_DENIED, 'ADMIN_OVERRIDE_DISABLED'], [$this->resolver->resolve($business, 'order_placement')->state, $this->resolver->resolve($business, 'order_placement')->reasonCode]);
        $this->assertSame(Entitlement::UNAVAILABLE, $this->resolver->resolve($business, 'broadcast')->state);
        $tools = app(EffectiveCapabilitiesResolver::class)->filterAllowedTools($business, ['Create_Order', 'Add_To_Cart', 'Search_Catalog']);
        $this->assertNotContains('Create_Order', $tools, 'the AI bot loses the ordering tools');
        $this->assertContains('Search_Catalog', $tools);

        $business->setFeatureOverride('analytics', false, 'Disabled');
        $owner = $this->owner($business);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/analytics/overview')->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');
    }

    public function test_a_suspended_payg_restaurant_is_denied_every_feature(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 3);
        $business->forceFill(['is_active' => false])->save();

        $states = array_unique(array_map(fn (Entitlement $e) => $e->state, $this->resolver->forBusiness($business->fresh())));
        $this->assertSame([Entitlement::ADMINISTRATIVELY_DENIED], array_values($states));
    }

    // ---- legacy weekly cohort ---------------------------------------------------------------------------------------

    public function test_legacy_weekly_restaurants_keep_their_plan_semantics_and_subscription_history(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $starter = $this->weekly('plan-starter', 'active');
        $business = $this->weekly('plan-business', 'active');
        $history = Subscription::orderBy('id')->get()->map->only(['id', 'plan_id', 'status', 'amount'])->all();

        $this->assertSame([Entitlement::NOT_PURCHASED, Entitlement::SOURCE_LEGACY_PLAN], [$this->resolver->resolve($starter, 'ai_bot')->state, $this->resolver->resolve($starter, 'ai_bot')->source]);
        $this->assertSame([true, true, false], [$business->hasFeature('ai_bot'), $business->hasFeature('table_ordering'), $business->hasFeature('broadcast')], 'Business plan unchanged, except the unfinished broadcast');
        foreach (array_diff(FeatureCatalog::keys(), ['broadcast', 'baileys_gateway']) as $feature) {
            $this->assertSame($starter->legacyPlanHasFeature($feature), $starter->hasFeature($feature), "legacy {$feature}");
        }
        Subscription::where('business_id', $business->id)->update(['status' => 'expired']);
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['ai_active' => true])])->save();
        $this->assertFalse($business->fresh()->isAiEnabled(), 'a legacy expired subscription still pauses the bot');
        Subscription::where('business_id', $business->id)->update(['status' => 'active']);
        $this->assertSame($history, Subscription::orderBy('id')->get()->map->only(['id', 'plan_id', 'status', 'amount'])->all(), 'no subscription is rewritten');
    }

    // ---- one decision everywhere ------------------------------------------------------------------------------------

    public function test_api_bot_and_dashboard_read_the_same_decision_for_every_feature(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $weekly = $this->weekly('plan-pro', 'active');
        config(['commercial_billing.prepaid_enabled' => true]);
        $payg = $this->prepaidRestaurant(approvedDaysAgo: 30);
        $payg->setFeatureOverride('knowledge_faqs', false, 'Off');
        $policy = app(BusinessAccessPolicy::class);

        foreach ([$payg->fresh(), $weekly] as $business) {
            $workspace = $this->workspace($business);
            foreach (FeatureCatalog::keys() as $feature) {
                $allowed = $this->resolver->allows($business, $feature);
                $this->assertSame($allowed, $business->hasFeature($feature), $feature);
                $this->assertSame($allowed, $policy->featureEnabled($business, $feature), $feature);
                $this->assertSame($allowed, $policy->premiumFeatureDenial($business, $feature) === null, $feature);
                $this->assertSame($allowed, $workspace['entitlements'][$feature]['allowed'], $feature);
                if (array_key_exists($feature, $workspace['features']) && $feature !== 'whatsapp_gateway') {
                    $this->assertSame($allowed, $workspace['features'][$feature], "workspace flag {$feature}");
                }
            }
        }
    }

    // ---- honest billing responses -----------------------------------------------------------------------------------

    public function test_payg_billing_responses_show_entitlements_never_an_invented_plan_or_price(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 3);
        Subscription::create(['business_id' => $business->id, 'plan_id' => 'plan-business', 'status' => 'trialing', 'billing_cycle' => 'monthly', 'amount' => 0, 'currency' => 'PKR',
            'trial_ends_at' => $business->trial_ends_at, 'current_period_ends_at' => $business->trial_ends_at]);
        $owner = $this->owner($business);
        $api = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id);

        $sub = $api->getJson('/api/v1/subscription')->assertOk()->json('data');
        $this->assertSame(['payg', 'trialing', 0, null, null], [$sub['subscription']['billing_model'], $sub['subscription']['status'], $sub['subscription']['amount'], $sub['subscription']['plan'], $sub['subscription']['current_period_ends_at']]);
        $this->assertStringNotContainsString('24999', json_encode($sub), 'the Business plan list price is never shown as what the restaurant pays');
        $this->assertSame('core', collect($sub['entitlements'])->firstWhere('feature', 'ai_bot')['state']);
        $this->assertSame([[], 'payg'], [$api->getJson('/api/v1/subscription/plans')->json('data.plans'), $api->getJson('/api/v1/subscription/plans')->json('data.billing_model')]);
        $workspace = $api->getJson('/api/v1/workspace')->assertOk()->json('data');
        $this->assertSame(['payg', 'payg'], [$workspace['plan'] ?? null, $workspace['billing_model'] ?? null]);
        $this->assertSame('unavailable', $api->getJson('/api/v1/billing/entitlements')->assertOk()->json('data.features.'.array_search('broadcast', FeatureCatalog::keys()).'.state'));
    }

    public function test_a_legacy_restaurant_without_a_subscription_is_not_shown_an_invented_active_plan(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $business = $this->weekly(null, null);
        $data = $this->actingAs($this->owner($business))->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/subscription')->assertOk()->json('data');

        $this->assertSame(['none', 0, null, null], [$data['subscription']['status'], $data['subscription']['amount'], $data['subscription']['plan'], $data['subscription']['current_period_ends_at']]);
    }

    public function test_a_legacy_subscription_shows_its_stored_amount_not_the_plan_list_price(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $business = $this->weekly('plan-business', 'trialing');
        $data = $this->actingAs($this->owner($business))->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/subscription')->assertOk()->json('data');

        $this->assertSame([0, 24999], [(int) $data['subscription']['amount'], (int) $data['subscription']['plan']['price_monthly']], 'stored 0, list price only inside the plan');
    }

    // ---- add-on foundation: disabled, nothing invented --------------------------------------------------------------

    public function test_add_on_purchases_are_disabled_and_nothing_is_debited(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 30);
        $this->fund($business, 500_000);
        $this->approvedSku('table_qr', ['table_ordering'], 99_900, 30, now()->subDay()); // approved, but sales are off
        $before = WalletTransaction::withoutGlobalScopes()->count();
        $api = $this->actingAs($this->owner($business))->withHeader('X-Business-Id', $business->id);

        $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k1'])->assertStatus(403)->assertJsonPath('error.code', 'ADDON_PURCHASES_DISABLED');
        $this->assertSame([[], false], [$api->getJson('/api/v1/billing/addons')->json('data.addons'), $api->getJson('/api/v1/billing/addons')->json('data.addon_purchases_enabled')]);
        $this->assertSame(Entitlement::CORE, $this->resolver->resolve($business->fresh(), 'table_ordering')->state, 'an approved SKU without sales never locks a feature');
        $this->assertSame([$before, 0], [WalletTransaction::withoutGlobalScopes()->count(), BusinessAddonPurchase::query()->count()]);
        $this->assertSame(0, AddonCatalogVersion::query()->where('sku', '!=', 'table_qr')->count(), 'nothing is seeded');
    }

    public function test_catalog_terms_are_validated_append_only_and_superadmin_only(): void
    {
        $catalog = app(AddonCatalogService::class);
        $owner = User::factory()->create();
        $codes = [];
        foreach ([
            fn () => $catalog->recordVersion('table_qr', 'Table QR', ['table_ordering'], 99_900, 30, 'approved', now(), 'PRD-1', null, (string) $owner->id),
            fn () => $catalog->recordVersion('ai_pack', 'AI pack', ['ai_bot'], 1_000, 30, 'draft', null, null, null, (string) $this->admin->id),
            fn () => $catalog->recordVersion('bcast', 'Broadcast', ['broadcast'], 1_000, 30, 'draft', null, null, null, (string) $this->admin->id),
            fn () => $catalog->recordVersion('table_qr', 'Table QR', ['table_ordering'], null, 30, 'approved', now(), 'PRD-1', null, (string) $this->admin->id),
            fn () => $catalog->recordVersion('table_qr', 'Table QR', ['table_ordering'], 99_900, 30, 'approved', now(), null, null, (string) $this->admin->id),
            fn () => $catalog->recordVersion('table_qr', 'Table QR', ['table_ordering'], -5, null, 'draft', null, null, null, (string) $this->admin->id),
        ] as $attempt) {
            try {
                $attempt();
                $codes[] = 'ok';
            } catch (InvalidArgumentException $e) {
                $codes[] = explode(':', $e->getMessage())[0];
            }
        }
        $this->assertSame(['ADDON_CATALOG_FORBIDDEN', 'ADDON_CATALOG_FEATURES_INVALID', 'ADDON_CATALOG_FEATURES_INVALID', 'ADDON_CATALOG_APPROVAL_INCOMPLETE', 'ADDON_CATALOG_APPROVAL_INCOMPLETE', 'ADDON_CATALOG_PRICE_INVALID'], $codes, 'core and unfinished features can never be sold');

        $draft = $catalog->recordVersion('table_qr', 'Table QR', ['table_ordering'], null, null, 'draft', null, null, 'Awaiting product', (string) $this->admin->id);
        $this->assertSame(1, $draft->version);
        $this->assertSame(2, $catalog->recordVersion('table_qr', 'Table QR', ['table_ordering'], null, null, 'draft', null, null, null, (string) $this->admin->id)->version);
        $this->expectException(\LogicException::class);
        $draft->update(['price_minor' => 1]);
    }

    public function test_when_explicitly_enabled_a_purchase_is_one_exact_idempotent_debit_and_renewals_are_contiguous(): void
    {
        config(['commercial_billing.addon_purchases_enabled' => true]);
        $business = $this->prepaidRestaurant(approvedDaysAgo: 30);
        $this->approvedSku('table_qr', ['table_ordering'], 99_900, 30, now()->subDay());
        $this->assertSame(Entitlement::NOT_PURCHASED, $this->resolver->resolve($business, 'table_ordering')->state);
        $api = $this->actingAs($this->owner($business))->withHeader('X-Business-Id', $business->id);

        $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k1'])->assertStatus(402)->assertJsonPath('error.code', 'ADDON_INSUFFICIENT_FUNDS');
        $this->assertSame([0, 0], [BusinessAddonPurchase::query()->count(), WalletTransaction::withoutGlobalScopes()->where('source_type', WalletService::SOURCE_ADDON)->count()], 'nothing held or debited');

        $this->fund($business, 150_000);
        $first = $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k1'])->assertStatus(201)->json('data');
        $replay = $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k1'])->assertOk()->json('data');
        $this->assertSame([$first['id'], true, 'purchase', 99_900], [$replay['id'], $replay['replayed'], $first['kind'], $first['amount_minor']]);
        $this->assertSame(['balance_minor' => 50_100, 'reserved_minor' => 0], array_intersect_key(app(WalletService::class)->summary((string) $business->id), ['balance_minor' => 1, 'reserved_minor' => 1]), 'one exact debit of 99,900 paisa');
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('source_type', WalletService::SOURCE_ADDON)->where('type', WalletTransaction::TYPE_DEBIT)->count());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity((string) $business->id)['ok'] ?? true);
        $state = $this->resolver->resolve($business->fresh(), 'table_ordering');
        $this->assertSame([Entitlement::PAID_ADDON, $first['period_ends_at']], [$state->state, $state->endsAt]);

        $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k2'])->assertStatus(402); // 50,100 < 99,900
        $this->fund($business, 100_000);
        $renewal = $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k2'])->assertStatus(201)->json('data');
        $this->assertSame(['renewal', $first['period_ends_at']], [$renewal['kind'], $renewal['period_starts_at']], 'contiguous, never overlapping');
        $api->postJson('/api/v1/billing/addons/other_sku/purchase', ['idempotency_key' => 'k1'])->assertStatus(409)->assertJsonPath('error.code', 'ADDON_IDEMPOTENCY_KEY_REUSED');

        Carbon::setTestNow(Carbon::parse($renewal['period_ends_at']));
        $this->assertSame(Entitlement::NOT_PURCHASED, $this->resolver->resolve($business->fresh(), 'table_ordering')->state, 'ends exactly at the period end');
        $this->expectException(\LogicException::class);
        BusinessAddonPurchase::query()->firstOrFail()->update(['amount_minor' => 1]);
    }

    public function test_a_weekly_restaurant_cannot_buy_an_add_on(): void
    {
        config(['commercial_billing.addon_purchases_enabled' => true, 'commercial_billing.prepaid_enabled' => false]);
        $business = $this->weekly('plan-pro', 'active');
        $this->approvedSku('table_qr', ['table_ordering'], 99_900, 30, now()->subDay());

        $this->expectExceptionMessage('ADDON_NOT_ELIGIBLE');
        app(AddonPurchaseService::class)->purchase((string) $business->id, 'table_qr', 'k', null);
    }

    public function test_superadmin_entitlement_reads_are_superadmin_only(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 3);
        $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/entitlements")->assertOk()->assertJsonPath('data.billing_model', 'payg');
        $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/addon-catalog')->assertOk()->assertJsonPath('data.addon_purchases_enabled', false)->assertJsonPath('data.skus', []);
        $detail = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}")->assertOk()->json('data.feature_access');
        $this->assertSame('core', collect($detail)->firstWhere('featureKey', 'ai_bot')['entitlementState']);
        $this->actingAs($this->owner($business))->getJson('/api/v1/superadmin/commercial-billing/addon-catalog')->assertStatus(403);
    }

    // ---- review: paid coverage is the purchased catalog version; no purchase during the trial ------------------------

    public function test_a_paid_period_keeps_exactly_the_coverage_of_the_catalog_version_it_was_bought_under(): void
    {
        config(['commercial_billing.addon_purchases_enabled' => true]);
        $early = $this->prepaidRestaurant(approvedDaysAgo: 30);
        $late = $this->prepaidRestaurant(approvedDaysAgo: 30);
        $this->fund($early, 300_000);
        $this->fund($late, 300_000);
        $catalog = app(AddonCatalogService::class);
        $purchases = app(AddonPurchaseService::class);
        $v1 = $this->approvedSku('ordering_plus', ['table_ordering'], 99_900, 30, now()->subDay());
        $first = $purchases->purchase((string) $early->id, 'ordering_plus', 'e1', null)['purchase'];
        $this->assertSame((string) $v1->id, $first->catalog_version_id);

        // Version 2 of the same SKU replaces feature A (table ordering) with feature B (voice ordering), at a new price.
        $v2 = $catalog->recordVersion('ordering_plus', 'Ordering plus', ['voice_ordering'], 50_000, 30, 'approved', now()->subMinute(), 'TEST-ONLY-2', null, (string) $this->admin->id);

        $state = fn (Business $b, string $f) => $this->resolver->resolve($b->fresh(), $f)->state;
        $this->assertSame([Entitlement::PAID_ADDON, Entitlement::NOT_PURCHASED], [$state($early, 'table_ordering'), $state($early, 'voice_ordering')],
            'the old purchase keeps A and is NOT granted B, which its version did not cover');

        $second = $purchases->purchase((string) $late->id, 'ordering_plus', 'l1', null)['purchase'];
        $this->assertSame([(string) $v2->id, 50_000], [$second->catalog_version_id, $second->amount_minor], 'a new purchase is pinned to the new version and its price');
        $this->assertSame([Entitlement::PAID_ADDON, Entitlement::CORE], [$state($late, 'voice_ordering'), $state($late, 'table_ordering')],
            'the new purchase covers B; A is no longer sold by any SKU, so it is core');

        // Sales switched off, then the SKU retired: the paid periods stay honoured with their own coverage until they end.
        config(['commercial_billing.addon_purchases_enabled' => false]);
        $this->assertSame([Entitlement::PAID_ADDON, Entitlement::CORE], [$state($early, 'table_ordering'), $state($early, 'voice_ordering')]);
        config(['commercial_billing.addon_purchases_enabled' => true]);
        $catalog->recordVersion('ordering_plus', 'Ordering plus', ['voice_ordering'], null, null, 'retired', null, null, 'Retired', (string) $this->admin->id);
        $this->assertSame([Entitlement::PAID_ADDON, Entitlement::PAID_ADDON], [$state($early, 'table_ordering'), $state($late, 'voice_ordering')]);
        $this->assertSame(Entitlement::CORE, $state($early, 'voice_ordering'), 'retired: nothing sells B, and the old purchase never covered it');

        // Exactly two debits, each the pinned price; nothing else touched the wallets.
        $debits = WalletTransaction::withoutGlobalScopes()->where('source_type', WalletService::SOURCE_ADDON)->where('type', WalletTransaction::TYPE_DEBIT)->orderBy('amount_minor')->pluck('amount_minor')->map(fn ($a) => (int) $a)->all();
        $this->assertSame([50_000, 99_900], $debits);
        $this->assertSame([200_100, 250_000], [app(WalletService::class)->summary((string) $early->id)['balance_minor'], app(WalletService::class)->summary((string) $late->id)['balance_minor']]);
    }

    public function test_two_sellable_skus_covering_one_feature_each_grant_it_only_when_bought(): void
    {
        config(['commercial_billing.addon_purchases_enabled' => true]);
        $buyer = $this->prepaidRestaurant(approvedDaysAgo: 30);
        $other = $this->prepaidRestaurant(approvedDaysAgo: 30);
        $this->fund($buyer, 200_000);
        $this->approvedSku('alpha_pack', ['table_ordering'], 99_900, 30, now()->subDay());
        $this->approvedSku('beta_pack', ['table_ordering', 'voice_ordering'], 120_000, 30, now()->subDay());

        $none = $this->resolver->resolve($other->fresh(), 'table_ordering');
        $this->assertSame([Entitlement::NOT_PURCHASED, 'alpha_pack'], [$none->state, $none->addonSku], 'deterministic SKU hint');

        app(AddonPurchaseService::class)->purchase((string) $buyer->id, 'beta_pack', 'b1', null);
        $table = $this->resolver->resolve($buyer->fresh(), 'table_ordering');
        $this->assertSame([Entitlement::PAID_ADDON, 'beta_pack'], [$table->state, $table->addonSku], 'the SKU actually bought, not the hint');
        $this->assertSame(Entitlement::PAID_ADDON, $this->resolver->resolve($buyer->fresh(), 'voice_ordering')->state);
        $this->assertSame(Entitlement::NOT_PURCHASED, $this->resolver->resolve($other->fresh(), 'voice_ordering')->state);
        $this->assertSame([0, 1], [WalletTransaction::withoutGlobalScopes()->where('business_id', $other->id)->count(),
            WalletTransaction::withoutGlobalScopes()->where('business_id', $buyer->id)->where('source_type', WalletService::SOURCE_ADDON)->where('type', WalletTransaction::TYPE_DEBIT)->count()]);
    }

    public function test_a_paid_add_on_cannot_be_bought_while_the_trial_covers_it(): void
    {
        config(['commercial_billing.addon_purchases_enabled' => true]);
        $business = $this->prepaidRestaurant(approvedDaysAgo: 3);
        $trialEnds = $business->trial_ends_at->copy();
        $trialStarted = $business->trial_started_at->copy();
        $this->fund($business, 500_000);
        $this->approvedSku('table_qr', ['table_ordering'], 99_900, 30, now()->subDay());
        $walletRows = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count();
        $api = $this->actingAs($this->owner($business))->withHeader('X-Business-Id', $business->id);

        $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'trial-1'])->assertStatus(409)->assertJsonPath('error.code', 'ADDON_TRIAL_ACTIVE');

        $this->assertSame([0, $walletRows], [BusinessAddonPurchase::query()->count(), WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count()], 'nothing held or debited');
        $this->assertSame([500_000, 0], [app(WalletService::class)->summary((string) $business->id)['balance_minor'], app(WalletService::class)->summary((string) $business->id)['reserved_minor']]);
        $this->assertEquals([$trialStarted, $trialEnds], [$business->fresh()->trial_started_at, $business->fresh()->trial_ends_at], 'trial dates untouched');
        $this->assertSame(Entitlement::TRIAL, $this->resolver->resolve($business->fresh(), 'table_ordering')->state);

        // The last trial second is still refused; from the end instant on, the purchase is an ordinary post-trial purchase.
        Carbon::setTestNow($trialEnds->copy()->subSecond());
        $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'trial-2'])->assertStatus(409)->assertJsonPath('error.code', 'ADDON_TRIAL_ACTIVE');
        Carbon::setTestNow($trialEnds);
        $bought = $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'after-1'])->assertStatus(201)->json('data');
        $this->assertSame([$trialEnds->toIso8601String(), 99_900], [$bought['period_starts_at'], $bought['amount_minor']], 'the paid period starts after the trial, never inside it');
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    private function prepaidRestaurant(int $approvedDaysAgo): Business
    {
        $business = Business::create([
            'name' => 'P6 '.uniqid(), 'slug' => 'p6-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        $approved = now()->subDays($approvedDaysAgo)->startOfSecond();
        $business->forceFill(['trial_started_at' => $approved, 'trial_ends_at' => $approved->copy()->addDays(14)])->save();
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    private function weekly(?string $planId, ?string $status): Business
    {
        $business = Business::create([
            'name' => 'P6W '.uniqid(), 'slug' => 'p6w-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        if ($planId !== null) {
            Subscription::create(['business_id' => $business->id, 'plan_id' => $planId, 'status' => $status, 'billing_cycle' => 'monthly', 'amount' => 0, 'currency' => 'PKR',
                'starts_at' => now()->subDays(5), 'current_period_ends_at' => now()->addDays(25)]);
        }
        $this->assertFalse(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    /** @param list<string> $features */
    private function approvedSku(string $sku, array $features, int $priceMinor, int $days, Carbon $from): AddonCatalogVersion
    {
        // Test-only terms: real SKUs and prices await product approval.
        return app(AddonCatalogService::class)->recordVersion($sku, 'Test '.$sku, $features, $priceMinor, $days, 'approved', $from, 'TEST-ONLY', null, (string) $this->admin->id);
    }

    /** @return array<string, mixed> */
    private function workspace(Business $business): array
    {
        return $this->actingAs($this->owner($business))->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/workspace')->assertOk()->json('data');
    }

    private function owner(Business $business): User
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return $owner;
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
