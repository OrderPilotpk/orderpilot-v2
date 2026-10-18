<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\GatewayEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppTransportFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_connection_respects_disabled_transport_feature_overrides(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);
        $business = Business::create([
            'name' => 'Burger House Hyd',
            'slug' => 'burger-house-hyd',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'is_active' => true,
            'metadata' => [
                'feature_overrides' => [
                    'baileys_gateway' => [
                        'enabled' => false,
                        'reason' => 'Admin disabled Baileys',
                    ],
                    'meta_cloud_api' => [
                        'enabled' => false,
                        'reason' => 'Admin disabled Meta Cloud API',
                    ],
                ],
            ],
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // 1. Connection status endpoint must report both features as false
        $res = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->getJson('/api/v1/whatsapp/connection');

        $res->assertStatus(200)
            ->assertJsonPath('data.features.baileys_gateway', false)
            ->assertJsonPath('data.features.meta_cloud_api', false);

        // 2. Baileys connect must be blocked with 403 FEATURE_DISABLED
        $connectRes = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/connect');

        $connectRes->assertStatus(403)
            ->assertJsonPath('error.code', 'FEATURE_DISABLED');

        // 3. Meta connect must be blocked with 403
        $metaRes = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'waba_id' => '123456',
                'phone_number_id' => '789012',
            ]);

        $metaRes->assertStatus(403);
    }

    public function test_whatsapp_connection_allows_only_enabled_transport(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);
        $business = Business::create([
            'name' => 'Pizza House Hyd',
            'slug' => 'pizza-house-hyd',
            'type' => 'restaurant',
            'phone' => '+923009876543',
            'is_active' => true,
            'metadata' => [
                'feature_overrides' => [
                    'baileys_gateway' => [
                        'enabled' => true,
                        'reason' => 'Allowed Baileys',
                    ],
                    'meta_cloud_api' => [
                        'enabled' => false,
                        'reason' => 'Disallowed Meta Cloud API',
                    ],
                ],
            ],
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $res = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->getJson('/api/v1/whatsapp/connection');

        $res->assertStatus(200)
            ->assertJsonPath('data.features.baileys_gateway', true)
            ->assertJsonPath('data.features.meta_cloud_api', false);

        // Meta connect should still be blocked
        $metaRes = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'waba_id' => '123456',
                'phone_number_id' => '789012',
            ]);

        $metaRes->assertStatus(403);
    }

    public function test_gateway_event_processor_ignores_inbound_message_when_connection_is_disconnected(): void
    {
        $business = Business::create([
            'name' => 'Disconnected Resto Transport',
            'slug' => 'disconnected-resto-transport',
            'phone' => '+923001234567',
            'is_active' => true,
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'disconnected',
            'meta_waba_id' => 'waba_disc_111',
            'meta_phone_number_id' => 'phone_disc_222',
        ]);

        $processor = app(GatewayEventProcessor::class);

        $result = $processor->process([
            'event_id' => 'evt_disc_msg_test_001',
            'event_type' => 'message.received',
            'session_id' => $connection->session_id,
            'connection_id' => $connection->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid.DISC_MSG_001',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'content' => 'Hello while disconnected',
            ],
        ]);

        $this->assertSame('ignored', $result['status']);
        $this->assertSame('connection_disconnected', $result['reason']);

        $this->assertDatabaseMissing('messages', [
            'business_id' => $business->id,
            'whatsapp_message_id' => 'wamid.DISC_MSG_001',
        ]);
    }

    public function test_pause_and_resume_endpoints_require_owner_role(): void
    {
        $owner = User::factory()->create(['is_superadmin' => false]);
        $manager = User::factory()->create(['is_superadmin' => false]);

        $business = Business::create([
            'name' => 'Role Check Resto',
            'slug' => 'role-check-resto',
            'phone' => '+923001234567',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $manager->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_phone_number_id' => 'phone_role_123',
        ]);

        // Manager attempting to pause must be forbidden (403)
        $managerPause = $this->actingAs($manager)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/pause');
        $managerPause->assertStatus(403);

        // Owner can pause
        $ownerPause = $this->actingAs($owner)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/pause');
        $ownerPause->assertStatus(200);

        // Manager attempting to resume must be forbidden (403)
        $managerResume = $this->actingAs($manager)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/resume');
        $managerResume->assertStatus(403);

        // Owner can resume
        $ownerResume = $this->actingAs($owner)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/resume');
        $ownerResume->assertStatus(200);
    }
}
