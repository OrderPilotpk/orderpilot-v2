<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use App\Services\TableOrderingAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MonthlyFeatureEntitlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_monthly_plan_enabled_feature_is_entitled(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'ai_bot' => true,
            'whatsapp_gateway' => true,
            'catalog_sync' => true,
            'order_placement' => true,
            'analytics' => true,
            'table_ordering' => true,
            'knowledge_faqs' => true,
        ]);

        $this->assertTrue($business->hasFeature('ai_bot'));
        $this->assertTrue($business->hasFeature('whatsapp_gateway'));
        $this->assertTrue($business->hasFeature('catalog_sync'));
        $this->assertTrue($business->hasFeature('order_placement'));
        $this->assertTrue($business->hasFeature('analytics'));
        $this->assertTrue($business->hasFeature('table_ordering'));
        $this->assertTrue($business->hasFeature('knowledge_faqs'));
    }

    public function test_monthly_plan_disabled_feature_is_not_entitled(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'ai_bot' => false,
            'whatsapp_gateway' => true,
            'catalog_sync' => true,
            'order_placement' => true,
            'analytics' => false,
            'table_ordering' => false,
            'voice_ordering' => false,
        ]);

        $this->assertFalse($business->hasFeature('ai_bot'));
        $this->assertTrue($business->hasFeature('whatsapp_gateway'));
        $this->assertFalse($business->hasFeature('analytics'));
        $this->assertFalse($business->hasFeature('table_ordering'));
        $this->assertFalse($business->hasFeature('voice_ordering'));
    }

    public function test_legacy_business_or_pro_plan_cannot_override_monthly_feature_snapshot(): void
    {
        // Business has legacy 'Business' plan string and active legacy Subscription
        $business = $this->monthlyBusinessWithFeatures([
            'analytics' => false,
            'table_ordering' => false,
            'broadcast' => false,
        ]);

        $business->update(['plan' => 'Business']);

        $legacyPlan = Plan::create([
            'id' => 'legacy-business-plan',
            'name' => 'Business',
            'slug' => 'business',
            'price_monthly' => 24999,
            'currency' => 'PKR',
            'max_staff_users' => 99,
            'features' => ['analytics' => true, 'table_ordering' => true, 'broadcast' => true],
        ]);

        Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $legacyPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'amount' => 24999,
        ]);

        // Authoritative Monthly snapshot MUST win over legacy plan and legacy subscription
        $this->assertFalse($business->hasFeature('analytics'));
        $this->assertFalse($business->hasFeature('table_ordering'));
        $this->assertFalse($business->hasFeature('broadcast'));
    }

    public function test_monthly_missing_or_invalid_subscription_fails_closed(): void
    {
        $business = Business::create([
            'name' => 'Monthly No Sub Cafe',
            'slug' => 'monthly-no-sub-cafe',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business', // Legacy column must NOT be used
        ]);

        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Monthly contract'
        );

        // No BusinessSubscription exists -> fail closed
        $this->assertFalse($business->hasFeature('ai_bot'));
        $this->assertFalse($business->hasFeature('catalog_sync'));
        $this->assertFalse($business->hasFeature('order_placement'));
        $this->assertFalse($business->hasFeature('whatsapp_gateway'));
    }

    public function test_monthly_missing_or_unknown_feature_key_fails_closed(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'ai_bot' => true,
        ]);

        $this->assertFalse($business->hasFeature('unknown_custom_feature_xyz'));
        $this->assertFalse($business->hasFeature('non_existent_key'));
    }

    public function test_superadmin_allow_and_deny_overrides_work_according_to_policy(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'ai_bot' => true,
            'table_ordering' => false,
        ]);

        $this->assertTrue($business->hasFeature('ai_bot'));
        $this->assertFalse($business->hasFeature('table_ordering'));

        // 1. SuperAdmin enables a feature that is disabled in the plan
        $business->setFeatureOverride('table_ordering', true, 'VIP beta test');
        $this->assertTrue($business->hasFeature('table_ordering'));
        $this->assertSame('VIP beta test', $business->getFeatureOverrideReason('table_ordering'));

        // 2. SuperAdmin denies a feature that is enabled in the plan
        $business->setFeatureOverride('ai_bot', false, 'Abuse restriction');
        $this->assertFalse($business->hasFeature('ai_bot'));
        $this->assertSame('Abuse restriction', $business->getFeatureOverrideReason('ai_bot'));

        // 3. Remove override -> reverts to plan snapshot
        $business->setFeatureOverride('table_ordering', null);
        $business->setFeatureOverride('ai_bot', null);
        $this->assertFalse($business->hasFeature('table_ordering'));
        $this->assertTrue($business->hasFeature('ai_bot'));
    }

    public function test_ai_enabled_in_plan_but_unpaid_monthly_blocks_operational_ai(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'ai_bot' => true,
        ]);
        $business->update(['ai_enabled' => true]);

        // Plan feature is entitled
        $this->assertTrue($business->hasFeature('ai_bot'));
        $this->assertTrue($business->isAiEnabled());

        // But Monthly subscription is suspended/unpaid
        $sub = BusinessSubscription::query()->where('business_id', $business->id)->firstOrFail();
        $sub->update([
            'status' => 'suspended',
            'trial_ends_at' => CarbonImmutable::now()->subDays(5),
        ]);

        $policy = app(BusinessServiceAccessPolicy::class);
        $aiDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);

        // Operational AI access is blocked by prepaid access policy even though feature is entitled in plan
        $this->assertFalse($aiDecision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $aiDecision['reason_code']);
    }

    public function test_ai_enabled_in_plan_and_fully_paid_monthly_allows_operational_ai(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'ai_bot' => true,
        ]);
        $business->update(['ai_enabled' => true]);

        // Plan feature is entitled and subscription is active/trialing
        $this->assertTrue($business->hasFeature('ai_bot'));
        $this->assertTrue($business->isAiEnabled());

        $policy = app(BusinessServiceAccessPolicy::class);
        $aiDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);

        $this->assertTrue($aiDecision['allowed']);
        $this->assertNull($aiDecision['reason_code']);
    }

    public function test_table_ordering_entitlement_follows_monthly_plan_version(): void
    {
        $service = app(TableOrderingAvailabilityService::class);

        $businessDisabled = $this->monthlyBusinessWithFeatures(['table_ordering' => false]);
        $this->assertFalse($service->isEntitled($businessDisabled));
        $this->assertFalse($service->isAvailable($businessDisabled, ['enabled' => true]));

        $businessEnabled = $this->monthlyBusinessWithFeatures(['table_ordering' => true]);
        $this->assertTrue($service->isEntitled($businessEnabled));
        $this->assertTrue($service->isAvailable($businessEnabled, ['enabled' => true]));
        $this->assertFalse($service->isAvailable($businessEnabled, ['enabled' => false]));
    }

    public function test_ppo_and_contractless_legacy_feature_behavior_unchanged(): void
    {
        // 1. PPO business with legacy subscription
        $ppo = Business::create([
            'name' => 'PPO Cafe',
            'slug' => 'ppo-cafe',
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        app(BillingContractService::class)->create(
            $ppo->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO'
        );

        $legacyProPlan = Plan::create([
            'id' => 'legacy-pro-plan',
            'name' => 'Pro',
            'slug' => 'pro',
            'price_monthly' => 12999,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => ['ai_bot' => true, 'analytics' => true, 'table_ordering' => false],
        ]);

        Subscription::create([
            'business_id' => $ppo->id,
            'plan_id' => $legacyProPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'amount' => 12999,
        ]);

        $this->assertTrue($ppo->hasFeature('ai_bot'));
        $this->assertTrue($ppo->hasFeature('analytics'));
        $this->assertFalse($ppo->hasFeature('table_ordering'));

        // 2. Expired legacy subscription on Monthly business does NOT pause Monthly AI
        $monthlyBusiness = $this->monthlyBusinessWithFeatures(['ai_bot' => true]);
        $monthlyBusiness->update(['ai_enabled' => true]);

        Subscription::create([
            'business_id' => $monthlyBusiness->id,
            'plan_id' => $legacyProPlan->id,
            'status' => 'expired',
            'billing_cycle' => 'monthly',
            'amount' => 12999,
        ]);

        $this->assertTrue($monthlyBusiness->isAiEnabled());
    }

    public function test_new_plan_version_does_not_mutate_existing_subscribers_entitlements(): void
    {
        $plan = Plan::create([
            'id' => 'dynamic-plan-v1',
            'name' => 'Standard Monthly',
            'slug' => 'standard-monthly',
            'price_monthly' => 5000,
            'currency' => 'PKR',
            'max_staff_users' => 2,
            'features' => [],
        ]);

        $versionService = app(SubscriptionPlanVersionService::class);

        // Version 1 has table_ordering => false
        $v1 = $versionService->create(
            $plan->id,
            [
                'price_minor' => 500000,
                'currency' => 'PKR',
                'staff_limit' => 2,
                'features_snapshot' => ['table_ordering' => false, 'ai_bot' => true],
            ],
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Initial Version'
        );

        $business = Business::create([
            'name' => 'Grand Cafe',
            'slug' => 'grand-cafe',
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Monthly'
        );

        app(BusinessSubscriptionService::class)->startTrial(
            $business->id,
            $v1->id,
            CarbonImmutable::parse('2026-01-01 UTC')
        );

        $this->assertFalse($business->hasFeature('table_ordering'));

        // Now Admin supersedes the plan with Version 2 which enables table_ordering
        $v2 = $versionService->supersedeOpenEnded(
            $plan->id,
            [
                'price_minor' => 600000,
                'currency' => 'PKR',
                'staff_limit' => 3,
                'features_snapshot' => ['table_ordering' => true, 'ai_bot' => true],
            ],
            CarbonImmutable::parse('2026-06-01 UTC'),
            'Version 2 with Table Ordering'
        );

        // Subscriber on Version 1 MUST NOT be mutated to Version 2 entitlements
        $business->refresh();
        $this->assertFalse($business->hasFeature('table_ordering'));
        $this->assertTrue($business->hasFeature('ai_bot'));
    }

    public function test_alias_mapping_resolution_for_monthly_features(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'order_placement' => true,
            'catalog_sync' => true,
            'whatsapp_gateway' => true,
            'knowledge_faqs' => true,
            'analytics' => true,
        ]);

        $this->assertTrue($business->hasFeature('orders'));
        $this->assertTrue($business->hasFeature('menu'));
        $this->assertTrue($business->hasFeature('inbox'));
        $this->assertTrue($business->hasFeature('knowledge'));
        $this->assertTrue($business->hasFeature('analytics'));
    }

    public function test_monthly_snapshot_analytics_false_and_legacy_metadata_features_analytics_true_is_denied(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'analytics' => false,
            'ai_bot' => true,
        ]);

        // Legacy metadata.features must NEVER override monthly snapshot
        $meta = $business->metadata ?? [];
        $meta['features'] = ['analytics' => true];
        $business->metadata = $meta;
        $business->save();

        $this->assertFalse($business->hasFeature('analytics'));
    }

    public function test_monthly_snapshot_ai_bot_false_and_legacy_attributes_features_true_is_denied(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'ai_bot' => false,
            'whatsapp_gateway' => true,
        ]);

        // Legacy attributes.features must NEVER override monthly snapshot
        $business->setRawAttributes(array_merge($business->getAttributes(), [
            'features' => ['ai_bot' => true],
        ]));

        $this->assertFalse($business->hasFeature('ai_bot'));
    }

    public function test_snapshot_string_false_or_truthy_non_boolean_does_not_enable_feature(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'analytics' => 'false',
            'table_ordering' => 'true',
            'voice_ordering' => 1,
            'ai_bot' => true,
        ]);

        // "false" string must fail closed
        $this->assertFalse($business->hasFeature('analytics'));

        // "true" string, 1 integer, etc., are malformed and must fail closed
        $this->assertFalse($business->hasFeature('table_ordering'));
        $this->assertFalse($business->hasFeature('voice_ordering'));

        // Strict boolean true works
        $this->assertTrue($business->hasFeature('ai_bot'));
    }

    public function test_ppo_legacy_metadata_features_behavior_remains_unchanged(): void
    {
        $ppo = Business::create([
            'name' => 'PPO Legacy Features Cafe',
            'slug' => 'ppo-legacy-features-cafe',
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        app(BillingContractService::class)->create(
            $ppo->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO'
        );

        // PPO can use legacy metadata.features when no active plan or explicit override exists
        $meta = $ppo->metadata ?? [];
        $meta['features'] = ['analytics' => true];
        $ppo->metadata = $meta;
        $ppo->save();

        $this->assertTrue($ppo->hasFeature('analytics'));
    }

    public function test_existing_prepaid_operational_restriction_cannot_be_bypassed_by_feature_override(): void
    {
        $business = $this->monthlyBusinessWithFeatures([
            'ai_bot' => false,
        ]);
        $business->update(['ai_enabled' => true]);

        // Suspend the monthly subscription (unpaid)
        $sub = BusinessSubscription::query()->where('business_id', $business->id)->firstOrFail();
        $sub->update([
            'status' => 'suspended',
            'trial_ends_at' => CarbonImmutable::now()->subDays(5),
        ]);

        // Explicit SuperAdmin override grants feature entitlement
        $business->setFeatureOverride('ai_bot', true, 'Admin test override');
        $this->assertTrue($business->hasFeature('ai_bot'));
        $this->assertTrue($business->isAiEnabled());

        // But prepaid operational policy STILL blocks execution due to suspended / unpaid subscription
        $policy = app(BusinessServiceAccessPolicy::class);
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
    }

    /**
     * Helper to create a Monthly business with a defined feature snapshot.
     */
    private function monthlyBusinessWithFeatures(array $featuresSnapshot): Business
    {
        $business = Business::create([
            'name' => 'Monthly Test '.Str::random(6),
            'slug' => 'monthly-test-'.Str::random(6),
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $now = CarbonImmutable::now();
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            $now->subMonth(),
            'Monthly contract'
        );

        $plan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Test Plan',
            'slug' => 'test-plan-'.Str::random(8),
            'price_monthly' => 1000,
            'currency' => 'PKR',
            'max_staff_users' => 1,
            'features' => [],
        ]);

        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            [
                'price_minor' => 100000,
                'currency' => 'PKR',
                'staff_limit' => 1,
                'features_snapshot' => $featuresSnapshot,
            ],
            $now->subMonth(),
            'Test version'
        );

        app(BusinessSubscriptionService::class)->startTrial(
            $business->id,
            $version->id,
            $now
        );

        return $business;
    }
}
