<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Models\SubscriptionUpgradeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\TestCase;

/** What SuperAdmin sees: the businesses list names a monthly restaurant's real plan, and a waiting upgrade request is announced. */
class AdminVisibilityTest extends TestCase
{
    use LifecycleFixtures;
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
    }

    public function test_the_businesses_list_shows_the_monthly_plan_a_restaurant_is_on(): void
    {
        $version = $this->publishedVersion(['public_storefront', 'web_ordering'], [], 400000, 'Storefront Pro');
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $this->startSubscription($business, $version);

        $row = collect($this->actingAs($this->admin())->getJson('/api/v1/superadmin/businesses')->assertOk()->json('data.data'))->firstWhere('id', $business->id);

        $this->assertSame('Storefront Pro', $row['plan']);
        $this->assertSame('Storefront Pro', $row['monthly_plan']['name']);
        $this->assertNotEmpty($row['monthly_plan']['state']);
    }

    public function test_business_360_names_the_monthly_plan_the_restaurant_is_really_on(): void
    {
        $version = $this->publishedVersion(['public_storefront', 'web_ordering'], [], 400000, 'Storefront Pro');
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $this->startSubscription($business, $version);

        $r = $this->actingAs($this->admin())->getJson('/api/v1/superadmin/businesses/'.$business->id)->assertOk();

        $this->assertStringStartsWith('Storefront Pro', $r->json('data.plan_access.active_subscription.plan_name'));
        $this->assertSame(4000, (int) $r->json('data.plan_access.active_subscription.amount'));
        $this->assertNotNull($r->json('data.plan_access.monthly_subscription.state'));
    }

    public function test_a_pending_upgrade_request_is_announced_in_the_admin_notifications_until_it_is_decided(): void
    {
        $version = $this->publishedVersion(['public_storefront', 'website_customization'], [], 200000, 'Branded');
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $request = SubscriptionUpgradeRequest::query()->create([
            'business_id' => $business->id, 'feature_key' => 'website_customization', 'requested_plan_id' => $version->plan_id, 'requested_plan_version_id' => $version->id,
            'accepted_price_minor' => 200000, 'status' => SubscriptionUpgradeRequest::PENDING,
        ]);
        $admin = $this->admin();

        $n = $this->actingAs($admin)->getJson('/api/v1/superadmin/notifications')->assertOk();
        $this->assertSame(1, $n->json('data.pending_upgrade_requests.count'));
        $this->assertSame('website_customization', $n->json('data.pending_upgrade_requests.items.0.feature'));

        $request->update(['status' => SubscriptionUpgradeRequest::DECLINED]);
        $this->assertSame(0, $this->actingAs($admin)->getJson('/api/v1/superadmin/notifications')->json('data.pending_upgrade_requests.count'));
    }
}
