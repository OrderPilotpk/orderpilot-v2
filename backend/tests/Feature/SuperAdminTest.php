<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Plan;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ConfiguresCommercialPricingTemplate;
use Tests\Support\SuperAdminStepUp;
use Tests\TestCase;

class SuperAdminTest extends TestCase
{
    use SuperAdminStepUp;
    use ConfiguresCommercialPricingTemplate;
    use RefreshDatabase;

    public function test_non_superadmin_user_cannot_access_superadmin_endpoints(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);

        $response = $this->actingAs($user)
            ->getJson('/api/v1/superadmin/overview');

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_SUPERADMIN');
    }

    public function test_superadmin_user_can_access_overview_and_health(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/overview');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'kpis' => [
                        'total_businesses',
                        'active_businesses',
                        'suspended_businesses',
                        'total_users',
                        'total_orders',
                        'total_revenue',
                    ],
                ],
            ]);

        $healthRes = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/system-health');

        $healthRes->assertStatus(200)
            ->assertJsonPath('data.services.backend_api.status', 'healthy');
    }

    public function test_system_health_asks_the_configured_gateway_on_its_real_health_route(): void
    {
        config(['services.whatsapp_gateway.url' => 'http://whatsapp-gateway-staging.orderpilot.internal:3001']);
        \Illuminate\Support\Facades\Http::fake(['whatsapp-gateway-staging.orderpilot.internal:3001/internal/health' => \Illuminate\Support\Facades\Http::response(['status' => 'healthy'])]);
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin)->getJson('/api/v1/superadmin/system-health')->assertOk()->assertJsonPath('data.services.wa_gateway.status', 'healthy');
    }

    public function test_superadmin_can_toggle_business_status_and_ai(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Test Restaurant',
            'slug' => 'test-restaurant',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'is_active' => true,
            'plan' => 'Pro',
            'ai_enabled' => true,
        ]);

        // Toggle status to false (suspended)
        $toggleStatusRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/toggle-status");

        $toggleStatusRes->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'is_active' => false,
        ]);

        // Toggle AI to false
        $toggleAiRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/toggle-ai");

        $toggleAiRes->assertStatus(200)
            ->assertJsonPath('data.ai_enabled', false);
    }

    public function test_superadmin_can_retrieve_gateway_sessions_with_real_metrics(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Session Test Store',
            'slug' => 'session-test-store',
            'type' => 'restaurant',
            'phone' => '+923009998877',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/gateway-sessions');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'total_connections',
                    'connected_count',
                    'disconnected_count',
                    'pending_count',
                    'messages_today',
                    'failed_messages_today',
                    'sessions',
                ],
            ]);
    }

    public function test_superadmin_can_retrieve_real_activity_logs(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        // Two recent restaurants with owners: the list names each owner and must load them in one query (the N+1 guard only
        // reports a lazy load on a list of more than one model).
        foreach (['Activity Owner' => 'activity-diner', 'Second Owner' => 'second-diner'] as $ownerName => $slug) {
            $owner = User::factory()->create(['name' => $ownerName, 'is_superadmin' => false]);
            $business = Business::create(['name' => ucfirst(str_replace('-', ' ', $slug)), 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true]);
            BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        }

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/activity');

        $this->assertStringContainsString('Activity Owner', $response->getContent());
        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'total',
                    'activities',
                ],
            ]);
    }

    public function test_superadmin_users_list_shows_each_users_real_role(): void
    {
        $admin = User::factory()->create(['name' => 'Platform Boss', 'is_superadmin' => true]);
        $business = Business::create(['name' => 'Role Diner', 'slug' => 'role-diner', 'type' => 'restaurant', 'is_active' => true]);
        foreach (['Role Owner' => 'owner', 'Role Manager' => 'manager', 'Role Operator' => 'operator'] as $name => $role) {
            $user = User::factory()->create(['name' => $name, 'is_superadmin' => false]);
            BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
        }

        $rows = collect($this->actingAs($admin)->getJson('/api/v1/superadmin/users')->assertOk()->json('data.users'));
        $roles = $rows->pluck('role', 'name');

        $this->assertSame('Super Admin', $roles['Platform Boss']);
        $this->assertSame('Owner', $roles['Role Owner']);
        $this->assertSame('Manager', $roles['Role Manager']);
        $this->assertSame('Staff', $roles['Role Operator']);
    }

    public function test_superadmin_can_get_and_update_platform_settings(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // GET settings
        $getRes = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/settings');

        $getRes->assertStatus(200)
            ->assertJsonPath('data.general.platformName', 'OrderPilot');

        // POST settings update
        $updateRes = $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/settings', [
                'general' => [
                    'platformName' => 'OrderPilot Pro Enterprise',
                    'supportEmail' => 'admin@orderpilot.ai',
                    'defaultCurrency' => 'PKR',
                    'defaultTimezone' => 'Asia/Karachi',
                    'allowPublicSignups' => true,
                ],
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.settings.general.platformName', 'OrderPilot Pro Enterprise');

        $this->assertDatabaseHas('system_settings', [
            'key' => 'platform_settings',
        ]);

        $this->actingAs($admin)->postJson('/api/v1/superadmin/settings', [
            'gateway' => ['sessionSecret' => 'must-never-persist'],
            'aiEngine' => ['apiKey' => 'must-never-persist'],
        ])->assertStatus(422);
        $stored = (string) DB::table('system_settings')->where('key', 'platform_settings')->value('value');
        $this->assertStringNotContainsString('must-never-persist', $stored);

        // Toggle allowPublicSignups to false and verify persistence and reload
        $disableRes = $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/settings', [
                'general' => [
                    'platformName' => 'OrderPilot Pro Enterprise',
                    'allowPublicSignups' => false,
                ],
            ]);
        $disableRes->assertStatus(200)
            ->assertJsonPath('data.settings.general.allowPublicSignups', false);

        $getDisabledRes = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/settings');
        $getDisabledRes->assertStatus(200)
            ->assertJsonPath('data.general.allowPublicSignups', false);
    }

    public function test_superadmin_can_toggle_broadcast_feature_override(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Broadcast Test Store',
            'slug' => 'broadcast-test-store',
            'type' => 'restaurant',
            'phone' => '+923001122334',
            'is_active' => true,
        ]);

        // 1. By default, broadcast is hidden and disabled
        $this->assertFalse($business->hasFeature('broadcast'));

        // 2. SuperAdmin checks feature_access in business detail
        $detailRes = $this->actingAs($admin)
            ->getJson("/api/v1/superadmin/businesses/{$business->id}");

        $detailRes->assertStatus(200);
        $featureAccess = collect($detailRes->json('data.feature_access'));
        $broadcastFeature = $featureAccess->firstWhere('featureKey', 'broadcast');

        $this->assertNotNull($broadcastFeature);
        $this->assertFalse($broadcastFeature['finalAccess']);
        $this->assertNull($broadcastFeature['planAccess']);

        // 3. SuperAdmin enables broadcast via override
        $enableRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/features", [
                'feature_key' => 'broadcast',
                'admin_override' => true,
                'reason' => 'Trial marketing access',
            ]);

        // Phase 6: the override is recorded, but broadcast is not implemented, so it stays unavailable (never enabled).
        $enableRes->assertStatus(200)
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.override', true);

        $business->refresh();
        $this->assertFalse($business->hasFeature('broadcast'));

        // 4. SuperAdmin disables broadcast back
        $disableRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/features", [
                'feature_key' => 'broadcast',
                'admin_override' => false,
                'reason' => 'Revoked',
            ]);

        $disableRes->assertStatus(200)
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.override', false);

        $business->refresh();
        $this->assertFalse($business->hasFeature('broadcast'));

        // 5. SuperAdmin resets override to null (Plan Default)
        $resetRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/features", [
                'feature_key' => 'broadcast',
                'admin_override' => null,
            ]);

        $resetRes->assertStatus(200)
            ->assertJsonPath('data.override', null);
    }

    public function test_superadmin_can_disconnect_reconnect_and_generate_qr(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'WA Test Store',
            'slug' => 'wa-test-store',
            'type' => 'restaurant',
            'phone' => '+923361815141',
            'is_active' => true,
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'status' => 'connected',
            'phone_number_id' => '+923361815141',
            'display_phone_number' => '+923361815141',
            'transport' => 'baileys',
        ]);

        // 1. Super Admin Disconnects WhatsApp
        $disconnectRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/disconnect");

        $disconnectRes->assertStatus(200)
            ->assertJsonPath('data.success', true);

        $connection->refresh();
        $this->assertEquals('disconnected', $connection->status);

        // 2. Super Admin Reconnects WhatsApp
        $reconnectRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/reconnect");

        $reconnectRes->assertStatus(200);

        // 3. Super Admin Generates New QR
        $qrRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/generate-qr");

        $qrRes->assertStatus(200);
    }

    public function test_superadmin_can_archive_restore_and_purge_business(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->withTwoFactor($admin);
        $business = Business::create([
            'name' => 'Archive Target Store',
            'slug' => 'archive-target-store',
            'type' => 'restaurant',
            'phone' => '+923009988776',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);

        // 1. Archive business (soft delete)
        $archiveRes = $this->actingAs($admin)
            ->deleteJson("/api/v1/superadmin/businesses/{$business->id}");

        $archiveRes->assertStatus(200)
            ->assertJsonPath('data.approval_status', 'archived');

        $this->assertSoftDeleted('businesses', ['id' => $business->id]);

        // 2. Fetch archived list
        $listRes = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/businesses?status=archived');

        $listRes->assertStatus(200)
            ->assertJsonFragment(['name' => 'Archive Target Store']);

        // 3. Restore business
        $restoreRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/restore");

        $restoreRes->assertStatus(200)
            ->assertJsonPath('data.approval_status', 'pending');

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'deleted_at' => null,
            'approval_status' => 'pending',
        ]);

        // 4. Archive again & Purge permanently (hard delete)
        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}");

        $purgeRes = $this->actingAs($admin)
            ->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->freshCode($admin), "reason" => "test purge reason"]);

        $purgeRes->assertStatus(200);

        $this->assertDatabaseMissing('businesses', ['id' => $business->id]);
    }

    public function test_superadmin_can_view_business_detail_by_uuid_or_slug(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Chill & Chase',
            'slug' => 'chill-and-chase',
            'type' => 'restaurant',
            'phone' => '+923001122334',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ebad Customer',
            'phone' => '+923005551122',
        ]);

        Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'customer_phone' => '+923005551122',
            'handling_mode' => 'human',
            'status' => 'open',
        ]);

        // 1. Lookup by UUID
        $uuidRes = $this->actingAs($admin)
            ->getJson("/api/v1/superadmin/businesses/{$business->id}");

        $uuidRes->assertStatus(200)
            ->assertJsonPath('data.id', $business->id)
            ->assertJsonPath('data.name', 'Chill & Chase')
            ->assertJsonPath('data.ai.humanTakeoversCount', 1);

        // 2. Lookup by slug
        $slugRes = $this->actingAs($admin)
            ->getJson("/api/v1/superadmin/businesses/{$business->slug}");

        $slugRes->assertStatus(200)
            ->assertJsonPath('data.id', $business->id)
            ->assertJsonPath('data.name', 'Chill & Chase');

        // 3. Lookup non-existent returns 404
        $notFoundRes = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/businesses/non-existent-uuid-or-slug');

        $notFoundRes->assertStatus(404)
            ->assertJsonPath('error.code', 'BUSINESS_NOT_FOUND');
    }

    public function test_superadmin_purging_business_permanently_removes_all_data_records_and_users(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->withTwoFactor($admin);
        $owner = User::factory()->create([
            'email' => 'unique_owner_to_purge@orderpilot.pk',
            'is_superadmin' => false,
        ]);

        $business = Business::create([
            'name' => 'Purge Test Diner',
            'slug' => 'purge-test-diner',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'John Customer',
            'phone' => '+923001112233',
        ]);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'customer_phone' => '+923001112233',
            'handling_mode' => 'ai',
            'status' => 'open',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello order please',
            'message_type' => 'text',
        ]);

        // Purge business
        $response = $this->actingAs($admin)
            ->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->freshCode($admin), "reason" => "test purge reason"]);

        $response->assertStatus(200);

        // Verify business row permanently gone
        $this->assertDatabaseMissing('businesses', ['id' => $business->id]);
        $this->assertDatabaseMissing('customers', ['business_id' => $business->id]);
        $this->assertDatabaseMissing('conversations', ['business_id' => $business->id]);
        $this->assertDatabaseMissing('messages', ['business_id' => $business->id]);
        $this->assertDatabaseMissing('business_members', ['business_id' => $business->id]);

        // Verify exclusive owner user account was purged completely
        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
    }

    public function test_superadmin_can_purge_business_with_complex_child_tables(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->withTwoFactor($admin);
        $business = Business::create([
            'name' => 'Complex Purge Store',
            'slug' => 'complex-purge-store',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Complex Customer',
            'phone' => '+923009990011',
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'order_number' => 'OP-9999',
            'customer_id' => $customer->id,
            'status' => 'completed',
            'subtotal' => 500,
            'delivery_fee' => 50,
            'discount' => 0,
            'total' => 550,
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'source' => 'whatsapp_ai',
            'placed_at' => now(),
        ]);

        DB::table('restaurant_order_items')->insert([
            'id' => (string) Str::uuid(),
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Zinger Burger',
            'unit_price' => 500,
            'quantity' => 1,
            'line_total' => 500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($admin)
            ->deleteJson("/api/v1/superadmin/businesses/{$business->id}/purge", ['totp_code' => $this->freshCode($admin), "reason" => "test purge reason"]);

        $response->assertStatus(200);

        $this->assertDatabaseMissing('businesses', ['id' => $business->id]);
        $this->assertDatabaseMissing('restaurant_orders', ['id' => $order->id]);
        $this->assertDatabaseMissing('restaurant_order_items', ['restaurant_order_id' => $order->id]);
    }

    public function test_superadmin_created_business_receives_lowercase_slug(): void
    {
        Plan::create([
            'id' => 'plan-business',
            'name' => 'Business',
            'slug' => 'business',
            'price_monthly' => 99.00,
            'price_yearly' => 990.00,
            'currency' => 'PKR',
            'max_staff_users' => 10,
            'max_monthly_conversations' => 10000,
            'features' => [],
            'is_active' => true,
            'is_public' => true,
        ]);

        $admin = User::factory()->create(['is_superadmin' => true]);

        config(['commercial_billing.prepaid_enabled' => true]); // a directly created restaurant is onboarded on PAYG only
        $response = $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/businesses', [
                'name' => 'John Owner',
                'email' => 'john.owner@example.com',
                'password' => 'Password123!',
                'business_name' => 'John Cenas Business 8UCSQ',
                'business_type' => 'restaurant',
                'phone' => '+923001234567',
                'currency' => 'PKR',
                'activate_immediately' => true,
                'plan_id' => 'business',
            ]);

        $response->assertStatus(201);
        $businessId = $response->json('data.id');
        $this->assertNotEmpty($businessId);

        $business = Business::findOrFail($businessId);
        $slug = $business->slug;

        $this->assertNotEmpty($slug);
        $this->assertEquals(strtolower($slug), $slug);
        $this->assertSame('john-cenas-business-8ucsq', $slug);
    }
}
