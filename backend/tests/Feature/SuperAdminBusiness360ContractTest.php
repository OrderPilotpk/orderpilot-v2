<?php

namespace Tests\Feature;

use App\Enums\BusinessMemberRole;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SuperAdminBusiness360ContractTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_membership_roles_use_business_members_role_and_inactive_status(): void
    {
        $business = Business::create([
            'name' => 'Membership Truth Cafe',
            'slug' => 'membership-truth-cafe',
            'type' => 'restaurant',
            'phone' => '+923000000000',
            'is_active' => true,
        ]);

        $owner = User::factory()->create([
            'name' => 'Owner Person',
            'email' => 'owner@truth.test',
            'phone' => '+923111111111',
            'is_superadmin' => false,
        ]);

        $manager = User::factory()->create([
            'name' => 'Manager Person',
            'email' => 'manager@truth.test',
            'phone' => '+923222222222',
            'is_superadmin' => false,
        ]);

        $disabledOperator = User::factory()->create([
            'name' => 'Operator Person',
            'email' => 'operator@truth.test',
            'phone' => null,
            'is_superadmin' => false,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => BusinessMemberRole::OWNER->value,
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $manager->id,
            'role' => BusinessMemberRole::MANAGER->value,
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $disabledOperator->id,
            'role' => BusinessMemberRole::OPERATOR->value,
            'is_active' => false,
        ]);

        $res = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}");

        $res->assertStatus(200);
        $users = collect($res->json('data.users'));

        $this->assertCount(3, $users);

        $ownerData = $users->firstWhere('id', (string) $owner->id);
        $this->assertEquals('owner', $ownerData['role']);
        $this->assertEquals('active', $ownerData['status']);
        $this->assertEquals('+923111111111', $ownerData['phone']);
        $this->assertNull($ownerData['lastLoginAt']);

        $managerData = $users->firstWhere('id', (string) $manager->id);
        $this->assertEquals('manager', $managerData['role']);
        $this->assertEquals('active', $managerData['status']);
        $this->assertEquals('+923222222222', $managerData['phone']);
        $this->assertNull($managerData['lastLoginAt']);

        $opData = $users->firstWhere('id', (string) $disabledOperator->id);
        $this->assertEquals('operator', $opData['role']);
        $this->assertEquals('disabled', $opData['status']);
        $this->assertNull($opData['phone']);
        $this->assertNull($opData['lastLoginAt']);
    }

    public function test_plan_access_contract_without_active_subscription(): void
    {
        $business = Business::create([
            'name' => 'No Sub Diner',
            'slug' => 'no-sub-diner',
            'type' => 'restaurant',
            'phone' => '+923000000001',
            'requested_plan' => 'pro',
            'trial_ends_at' => now()->addDays(2),
            'is_active' => true,
        ]);

        $res = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}");

        $res->assertStatus(200);
        $res->assertJsonPath('data.plan_access.active_subscription', null);
        $res->assertJsonPath('data.plan_access.requested_plan', 'pro');
        $res->assertJsonPath('data.plan_access.trial_expired', false);

        $features = collect($res->json('data.feature_access'));
        $aiFeature = $features->firstWhere('featureKey', 'ai_bot');
        $this->assertNull($aiFeature['planAccess'], 'When no active subscription plan exists, planAccess must be null');
    }

    public function test_plan_access_contract_with_active_subscription_and_feature_override(): void
    {
        $plan = Plan::create([
            'id' => 'starter-plan-test',
            'name' => 'Starter Growth',
            'slug' => 'starter-growth',
            'price_monthly' => 4500.0,
            'price_yearly' => 45000.0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'max_monthly_conversations' => 1000,
            'features' => [
                'ai_bot' => true,
                'broadcast' => false,
                'voice_ordering' => false,
                'order_placement' => true,
            ],
            'is_active' => true,
            'is_public' => true,
        ]);

        $business = Business::create([
            'name' => 'Subscribed Bistro',
            'slug' => 'subscribed-bistro',
            'type' => 'restaurant',
            'phone' => '+923000000002',
            'is_active' => true,
        ]);

        $sub = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'amount' => 4500.0,
            'currency' => 'PKR',
            'starts_at' => now()->subDays(5),
            'current_period_ends_at' => now()->addDays(25),
        ]);

        // Override broadcast and voice ordering to true even though planAccess is false
        $business->setFeatureOverride('broadcast', true, 'VIP access granted');
        $business->setFeatureOverride('voice_ordering', true, 'VIP voice');

        $res = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}");

        $res->assertStatus(200);
        $res->assertJsonPath('data.plan_access.active_subscription.id', (string) $sub->id);
        $res->assertJsonPath('data.plan_access.active_subscription.plan_name', 'Starter Growth');
        $res->assertJsonPath('data.plan_access.active_subscription.status', 'active');
        $res->assertJsonPath('data.plan_access.active_subscription.billing_cycle', 'monthly');
        $this->assertEquals(4500, $res->json('data.plan_access.active_subscription.amount'));

        $features = collect($res->json('data.feature_access'));

        $aiFeature = $features->firstWhere('featureKey', 'ai_bot');
        $this->assertTrue($aiFeature['planAccess']);
        $this->assertTrue($aiFeature['finalAccess']);
        $this->assertNull($aiFeature['adminOverride']);

        $broadcastFeature = $features->firstWhere('featureKey', 'broadcast');
        $this->assertFalse($broadcastFeature['planAccess']);
        $this->assertTrue($broadcastFeature['adminOverride']);
        // Phase 6: broadcast is not implemented, so no override can make it accessible (it is "unavailable" for everyone).
        $this->assertFalse($broadcastFeature['finalAccess']);
        $this->assertSame('unavailable', $broadcastFeature['entitlementState']);
        $this->assertEquals('VIP access granted', $broadcastFeature['overrideReason']);

        // An override still beats the legacy plan for an implemented feature.
        $voice = $features->firstWhere('featureKey', 'voice_ordering');
        $this->assertSame([false, true, true, 'core', 'admin_override'], [$voice['planAccess'], $voice['adminOverride'], $voice['finalAccess'], $voice['entitlementState'], $voice['entitlementSource']]);
    }

    public function test_whatsapp_connection_contract_null_when_missing_and_real_when_present(): void
    {
        $businessWithoutWa = Business::create([
            'name' => 'No WA Business',
            'slug' => 'no-wa-business',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $res1 = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$businessWithoutWa->id}");
        $res1->assertStatus(200);
        $res1->assertJsonPath('data.whatsapp.connectionMethod', null);
        $res1->assertJsonPath('data.whatsapp.number', null);
        $res1->assertJsonPath('data.whatsapp.status', 'disconnected');

        $businessWithWa = Business::create([
            'name' => 'With WA Business',
            'slug' => 'with-wa-business',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        WhatsAppConnection::create([
            'business_id' => $businessWithWa->id,
            'status' => 'connected',
            'transport' => 'baileys',
            'display_phone_number' => '+923001234567',
            'connected_at' => now()->subDays(1),
        ]);

        $res2 = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$businessWithWa->id}");
        $res2->assertStatus(200);
        $res2->assertJsonPath('data.whatsapp.connectionMethod', 'Baileys Multi-Device');
        $res2->assertJsonPath('data.whatsapp.number', '+923001234567');
        $res2->assertJsonPath('data.whatsapp.status', 'connected');
    }

    public function test_activity_message_events_do_not_expose_raw_content(): void
    {
        $business = Business::create([
            'name' => 'Secret Chat Cafe',
            'slug' => 'secret-chat-cafe',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Secret Customer',
            'phone' => '+923009999999',
        ]);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'open',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'My secret password or private message 12345',
            'message_type' => 'text',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'AI reply containing sensitive user text',
            'message_type' => 'text',
        ]);

        $res = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}");

        $res->assertStatus(200);
        $logs = collect($res->json('data.activity_logs'));

        $this->assertNotEmpty($logs);
        foreach ($logs as $log) {
            $this->assertStringNotContainsString('My secret password', $log['details']);
            $this->assertStringNotContainsString('sensitive user text', $log['details']);
        }
    }

    public function test_impersonate_token_endpoint_returns_safe_business_and_owner_context(): void
    {
        $business = Business::create([
            'name' => 'Impersonation Target Store',
            'slug' => 'impersonation-target-store',
            'type' => 'restaurant',
            'currency' => 'PKR',
            'is_active' => true,
        ]);

        $owner = User::factory()->create([
            'name' => 'Store Owner',
            'email' => 'owner@target.pk',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => BusinessMemberRole::OWNER->value,
            'is_active' => true,
        ]);

        $res = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/impersonate");

        $res->assertStatus(200)
            ->assertJsonPath('data.business.id', $business->id)
            ->assertJsonPath('data.business.name', 'Impersonation Target Store')
            ->assertJsonPath('data.owner.id', $owner->id)
            ->assertJsonPath('data.owner.email', 'owner@target.pk');

        $this->assertArrayNotHasKey('password', $res->json('data.owner'));
        $this->assertArrayNotHasKey('remember_token', $res->json('data.owner'));
    }

    public function test_existing_business_status_toggle_remains_functional(): void
    {
        $business = Business::create([
            'name' => 'Toggle Status Lounge',
            'slug' => 'toggle-status-lounge',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $res = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/toggle-status");
        $res->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse($business->fresh()->is_active);

        $res2 = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/toggle-status");
        $res2->assertStatus(200)
            ->assertJsonPath('data.is_active', true);

        $this->assertTrue($business->fresh()->is_active);
    }
}
