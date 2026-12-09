<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What the SuperAdmin console reports as a restaurant's effective feature access must match what the API really enforces. */
class SuperAdminFeatureReportingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    private function restaurant(bool $prepaid, string $plan = 'Starter', int $trialDays = -3): array
    {
        $business = Business::create([
            'name' => 'Report '.uniqid(), 'slug' => 'report-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'plan' => $plan,
            'is_active' => true, 'approval_status' => 'approved', 'metadata' => ['ai_active' => true],
            'capabilities' => ['inbox', 'menu', 'orders', 'customers', 'knowledge', 'analytics', 'whatsapp_gateway'],
        ]);
        $business->forceFill(['trial_ends_at' => now()->addDays($trialDays)])->save();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        if ($prepaid) {
            app(BillingModeService::class)->assignToNewBusiness($business);
        }

        return [$owner, $business->fresh()];
    }

    /** @return array<string, mixed> the console's row for one feature */
    private function reported(Business $business, string $feature): array
    {
        $rows = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/businesses/'.$business->id)->assertOk()->json('data.feature_access');

        return collect($rows)->firstWhere('featureKey', $feature);
    }

    private function override(Business $business, string $feature, ?bool $value)
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/superadmin/businesses/'.$business->id.'/features', [
            'feature_key' => $feature, 'admin_override' => $value, 'reason' => 'QA review',
        ]);
    }

    private function apiAllows(User $owner, Business $business, string $url): bool
    {
        return $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson($url)->status() === 200;
    }

    public function test_prepaid_core_features_report_as_effective_with_an_empty_wallet_and_follow_an_explicit_disable(): void
    {
        [$owner, $business] = $this->restaurant(prepaid: true, plan: 'Starter', trialDays: -3);
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['available_minor']);

        // Analytics is in the console's feature list; Knowledge is reported through the override response.
        $this->assertTrue($this->apiAllows($owner, $business, '/api/v1/knowledge/faqs'));
        $row = $this->reported($business, 'analytics');
        $this->assertTrue($row['finalAccess']);          // the legacy plan omits it, yet the effective access is on
        $this->assertNull($row['adminOverride']);
        $this->assertNull($row['planAccess']);           // untouched: it still describes only the subscription plan
        $this->assertTrue($this->apiAllows($owner, $business, '/api/v1/analytics/overview'));

        foreach (['analytics' => '/api/v1/analytics/overview', 'knowledge_faqs' => '/api/v1/knowledge/faqs'] as $feature => $url) {
            // Explicit disable: the override response, the console row and the API all say off.
            $response = $this->override($business, $feature, false)->assertOk();
            $this->assertFalse($response->json('data.enabled'));
            $this->assertFalse($response->json('data.override'));
            if ($feature === 'analytics') {
                $row = $this->reported($business->fresh(), 'analytics');
                $this->assertSame([false, false], [$row['finalAccess'], $row['adminOverride']]);
            }
            $this->assertFalse($this->apiAllows($owner, $business->fresh(), $url));

            // Remove the disable: back to on everywhere.
            $response = $this->override($business, $feature, null)->assertOk();
            $this->assertTrue($response->json('data.enabled'));
            $this->assertNull($response->json('data.override'));
            if ($feature === 'analytics') {
                $this->assertTrue($this->reported($business->fresh(), 'analytics')['finalAccess']);
            }
            $this->assertTrue($this->apiAllows($owner, $business->fresh(), $url));
        }
    }

    public function test_the_impersonation_feature_summary_agrees_for_analytics(): void
    {
        [, $business] = $this->restaurant(prepaid: true, plan: 'Starter');
        $this->assertTrue($this->actingAs($this->admin)->postJson('/api/v1/superadmin/businesses/'.$business->id.'/impersonate')->assertOk()->json('data.business.features.analytics'));

        $this->override($business, 'analytics', false)->assertOk();
        $this->assertFalse($this->actingAs($this->admin)->postJson('/api/v1/superadmin/businesses/'.$business->id.'/impersonate')->assertOk()->json('data.business.features.analytics'));
    }

    public function test_weekly_effective_access_is_unchanged(): void
    {
        [$starterOwner, $starter] = $this->restaurant(prepaid: false, plan: 'Starter', trialDays: 5);
        $this->assertFalse($this->reported($starter, 'analytics')['finalAccess']);
        $this->assertFalse($this->override($starter, 'knowledge_faqs', null)->assertOk()->json('data.enabled'));
        $this->assertFalse($this->override($starter, 'analytics', null)->assertOk()->json('data.enabled'));

        // An explicit enable still turns it on, an explicit disable on a full plan still turns it off.
        $this->assertTrue($this->override($starter, 'analytics', true)->assertOk()->json('data.enabled'));
        $this->assertTrue($this->reported($starter->fresh(), 'analytics')['finalAccess']);
        $this->assertTrue($this->apiAllows($starterOwner, $starter->fresh(), '/api/v1/analytics/overview'));

        [, $full] = $this->restaurant(prepaid: false, plan: 'Business', trialDays: 5);
        $this->assertTrue($this->reported($full, 'analytics')['finalAccess']);
        $this->assertFalse($this->override($full, 'analytics', false)->assertOk()->json('data.enabled'));
        $this->assertFalse($this->reported($full->fresh(), 'analytics')['finalAccess']);
    }

    public function test_other_features_keep_the_same_reporting_and_planaccess_is_untouched(): void
    {
        [, $business] = $this->restaurant(prepaid: true, plan: 'Starter');
        $policy = app(BusinessAccessPolicy::class);

        foreach (['ai_bot', 'broadcast', 'voice_ordering'] as $feature) {
            $row = $this->reported($business, $feature);
            if ($row === null) {
                continue; // not in the console's catalogue
            }
            $this->assertSame($business->hasFeature($feature), $row['finalAccess'], $feature);
            $this->assertSame($business->hasFeature($feature), $policy->featureEnabled($business, $feature), $feature);
        }
        // planAccess comes from the subscription plan only; without one it stays null.
        $this->assertNull($this->reported($business, 'analytics')['planAccess']);
    }
}
