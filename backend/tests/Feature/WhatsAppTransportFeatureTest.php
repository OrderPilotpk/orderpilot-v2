<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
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
}
