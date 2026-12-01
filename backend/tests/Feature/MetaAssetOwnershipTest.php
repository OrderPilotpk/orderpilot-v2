<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaAssetOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $userA;

    private Business $businessA;

    private User $userB;

    private Business $businessB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userA = User::factory()->create();
        $this->businessA = Business::create([
            'name' => 'Business Alpha',
            'slug' => 'business-alpha',
            'email' => 'alpha@test.com',
            'phone' => '+923001111111',
            'is_active' => true,
        ]);
        BusinessMember::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->userA->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->userB = User::factory()->create();
        $this->businessB = Business::create([
            'name' => 'Business Beta',
            'slug' => 'business-beta',
            'email' => 'beta@test.com',
            'phone' => '+923002222222',
            'is_active' => true,
        ]);
        BusinessMember::create([
            'business_id' => $this->businessB->id,
            'user_id' => $this->userB->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        config(['services.meta.app_id' => 'APP_TEST', 'services.meta.app_secret' => 'SECRET_TEST']);

        Http::fake([
            // Meta's answer about what the signed-in person was granted: only WABA_100 (the first matching stub wins).
            'https://graph.facebook.com/*/debug_token*' => Http::response([
                'data' => ['is_valid' => true, 'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['WABA_100']]]],
            ], 200),
            'https://graph.facebook.com/*' => Http::response([
                'display_phone_number' => '+15552009065',
                'verified_name' => 'Test Meta Store',
                'success' => true,
            ], 200),
        ]);
    }

    public function test_active_cross_tenant_waba_protection_rejects_second_business(): void
    {
        // Business A connects WABA X
        $resA = $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_alpha',
                'waba_id' => 'WABA_100',
                'phone_number_id' => 'PHONE_100',
            ]);
        $resA->assertStatus(200);

        // Business B attempts to connect the same WABA X while A is active
        $resB = $this->actingAs($this->userB)
            ->withHeaders(['X-Business-Id' => $this->businessB->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_beta',
                'waba_id' => 'WABA_100',
                'phone_number_id' => 'PHONE_200',
            ]);

        $resB->assertStatus(422)
            ->assertJsonPath('error.code', 'META_ASSET_ALREADY_LINKED')
            ->assertJsonPath('error.message', 'This Meta WABA ID is already connected to another business workspace.');

        // Verify Business A remains actively connected and untouched
        $this->assertDatabaseHas('whatsapp_connections', [
            'business_id' => $this->businessA->id,
            'meta_waba_id' => 'WABA_100',
            'status' => 'connected',
        ]);
    }

    private function connect(User $user, Business $business, array $payload)
    {
        return $this->actingAs($user)->withHeaders(['X-Business-Id' => $business->id])
            ->postJson('/api/v1/whatsapp/meta-connect', $payload + ['access_token' => 'token_'.$business->slug]);
    }

    public function test_a_number_can_be_moved_to_another_workspace_when_the_owner_agrees_and_meta_confirms_control(): void
    {
        $this->connect($this->userA, $this->businessA, ['waba_id' => 'WABA_100', 'phone_number_id' => 'PHONE_100'])->assertStatus(200);

        // Without agreeing, the move is refused and the screen is told it may offer one.
        $this->connect($this->userB, $this->businessB, ['waba_id' => 'WABA_100', 'phone_number_id' => 'PHONE_100'])
            ->assertStatus(422)->assertJsonPath('error.code', 'META_ASSET_ALREADY_LINKED')->assertJsonPath('error.details.can_transfer', true);
        $this->assertSame('connected', WhatsAppConnection::withoutGlobalScopes()->where('business_id', $this->businessA->id)->value('status'));

        // After agreeing, with Meta confirming control of WABA_100, it moves.
        $this->connect($this->userB, $this->businessB, ['waba_id' => 'WABA_100', 'phone_number_id' => 'PHONE_100', 'confirm_transfer' => true])
            ->assertStatus(200);

        $old = WhatsAppConnection::withoutGlobalScopes()->where('business_id', $this->businessA->id)->first();
        $this->assertSame('disconnected', $old->status);
        $this->assertNull($old->meta_waba_id);
        $this->assertNull($old->meta_phone_number_id);
        $this->assertNull($old->meta_access_token);
        $this->assertDatabaseHas('whatsapp_connections', [
            'business_id' => $this->businessB->id, 'meta_waba_id' => 'WABA_100', 'meta_phone_number_id' => 'PHONE_100', 'status' => 'connected',
        ]);
    }

    public function test_agreeing_is_not_enough_when_meta_does_not_say_the_person_controls_that_whatsapp_account(): void
    {
        // debug_token only grants WABA_100, so a claim on WABA_777 cannot be proven.
        $this->connect($this->userA, $this->businessA, ['waba_id' => 'WABA_777', 'phone_number_id' => 'PHONE_777'])->assertStatus(200);

        $this->connect($this->userB, $this->businessB, ['waba_id' => 'WABA_777', 'phone_number_id' => 'PHONE_777', 'confirm_transfer' => true])
            ->assertStatus(422)->assertJsonPath('error.code', 'META_ASSET_ALREADY_LINKED');

        $this->assertDatabaseHas('whatsapp_connections', ['business_id' => $this->businessA->id, 'meta_waba_id' => 'WABA_777', 'status' => 'connected']);
        $this->assertDatabaseMissing('whatsapp_connections', ['business_id' => $this->businessB->id, 'meta_waba_id' => 'WABA_777']);
    }

    public function test_active_cross_tenant_phone_number_protection_rejects_second_business(): void
    {
        // Business A connects with Phone ID PHONE_999 under WABA_AAA
        $resA = $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_alpha',
                'waba_id' => 'WABA_AAA',
                'phone_number_id' => 'PHONE_999',
            ]);
        $resA->assertStatus(200);

        // Business B attempts to connect with same Phone ID PHONE_999 under WABA_BBB
        $resB = $this->actingAs($this->userB)
            ->withHeaders(['X-Business-Id' => $this->businessB->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_beta',
                'waba_id' => 'WABA_BBB',
                'phone_number_id' => 'PHONE_999',
            ]);

        $resB->assertStatus(422)
            ->assertJsonPath('error.code', 'META_ASSET_ALREADY_LINKED')
            ->assertJsonPath('error.message', 'This Meta Phone Number ID is already connected to another business workspace.');
    }

    public function test_same_business_idempotent_reconnect_succeeds(): void
    {
        // Business A connects WABA_100
        $res1 = $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_initial',
                'waba_id' => 'WABA_100',
                'phone_number_id' => 'PHONE_100',
            ]);
        $res1->assertStatus(200);

        // Business A reconnects WABA_100 with a updated token
        $res2 = $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_refreshed',
                'waba_id' => 'WABA_100',
                'phone_number_id' => 'PHONE_100',
            ]);

        $res2->assertStatus(200)
            ->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.meta_waba_id', 'WABA_100');

        $this->assertEquals(1, WhatsAppConnection::where('meta_waba_id', 'WABA_100')->count());
    }

    public function test_released_waba_reuse_by_another_workspace_succeeds(): void
    {
        // Business A connects WABA_100
        $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_alpha',
                'waba_id' => 'WABA_100',
                'phone_number_id' => 'PHONE_100',
            ])->assertStatus(200);

        // Business A disconnects through OrderPilot API
        $discRes = $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->deleteJson('/api/v1/whatsapp/connection');
        $discRes->assertStatus(200);

        // Confirm Business A's Meta credentials and identifiers were released as designed
        $connA = WhatsAppConnection::where('business_id', $this->businessA->id)->first();
        $this->assertEquals('disconnected', $connA->status);
        $this->assertNull($connA->meta_waba_id);
        $this->assertNull($connA->meta_phone_number_id);
        $this->assertNull($connA->meta_access_token);
        $this->assertFalse($connA->coex_enabled);

        // Business B connects WABA_100 -> MUST succeed
        $resB = $this->actingAs($this->userB)
            ->withHeaders(['X-Business-Id' => $this->businessB->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_beta',
                'waba_id' => 'WABA_100',
                'phone_number_id' => 'PHONE_100',
            ]);

        $resB->assertStatus(200)
            ->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.meta_waba_id', 'WABA_100');

        $this->assertDatabaseHas('whatsapp_connections', [
            'business_id' => $this->businessB->id,
            'meta_waba_id' => 'WABA_100',
            'status' => 'connected',
        ]);
    }

    public function test_stale_legacy_disconnected_record_reclaimed_safely(): void
    {
        // Simulate a historical legacy row for Business A with stale WABA metadata while status is disconnected
        WhatsAppConnection::create([
            'business_id' => $this->businessA->id,
            'session_id' => $this->businessA->id,
            'transport' => 'meta_cloud',
            'status' => 'disconnected',
            'meta_waba_id' => 'WABA_STALE',
            'meta_phone_number_id' => 'PHONE_STALE',
            'coex_enabled' => false,
        ]);

        // Business B connects WABA_STALE -> Onboarding must NOT be blocked by stale disconnected row
        $resB = $this->actingAs($this->userB)
            ->withHeaders(['X-Business-Id' => $this->businessB->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_beta',
                'waba_id' => 'WABA_STALE',
                'phone_number_id' => 'PHONE_STALE',
            ]);

        $resB->assertStatus(200)
            ->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.meta_waba_id', 'WABA_STALE');

        // Business A's stale row metadata must be safely reclaimed/nulled out
        $connA = WhatsAppConnection::where('business_id', $this->businessA->id)->first();
        $this->assertNull($connA->meta_waba_id);
        $this->assertNull($connA->meta_phone_number_id);

        // Business B owns the active WABA_STALE
        $connB = WhatsAppConnection::where('business_id', $this->businessB->id)->first();
        $this->assertEquals('WABA_STALE', $connB->meta_waba_id);
        $this->assertEquals('connected', $connB->status);
    }

    public function test_active_record_never_auto_stolen(): void
    {
        // Business A is active on WABA_ACTIVE
        WhatsAppConnection::create([
            'business_id' => $this->businessA->id,
            'session_id' => $this->businessA->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_waba_id' => 'WABA_ACTIVE',
            'meta_phone_number_id' => 'PHONE_ACTIVE',
            'coex_enabled' => true,
        ]);

        // Business B tries same asset
        $resB = $this->actingAs($this->userB)
            ->withHeaders(['X-Business-Id' => $this->businessB->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_beta',
                'waba_id' => 'WABA_ACTIVE',
                'phone_number_id' => 'PHONE_ACTIVE',
            ]);

        $resB->assertStatus(422)
            ->assertJsonPath('error.code', 'META_ASSET_ALREADY_LINKED');

        // Business A's active connection is unchanged and remains active owner
        $connA = WhatsAppConnection::where('business_id', $this->businessA->id)->first();
        $this->assertEquals('connected', $connA->status);
        $this->assertEquals('WABA_ACTIVE', $connA->meta_waba_id);
    }

    public function test_disconnect_cleanup_consistency_across_owner_and_super_admin(): void
    {
        // 1. Business A connects Meta Cloud API
        $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_alpha',
                'waba_id' => 'WABA_OWNER_DISC',
                'phone_number_id' => 'PHONE_OWNER_DISC',
            ])->assertStatus(200);

        // Owner disconnects
        $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->deleteJson('/api/v1/whatsapp/connection')
            ->assertStatus(200);

        $connA = WhatsAppConnection::where('business_id', $this->businessA->id)->first();
        $this->assertEquals('disconnected', $connA->status);
        $this->assertNull($connA->meta_waba_id);
        $this->assertNull($connA->meta_phone_number_id);
        $this->assertNull($connA->meta_access_token);
        $this->assertNull($connA->phone_number_id);
        $this->assertNull($connA->display_phone_number);
        $this->assertFalse($connA->coex_enabled);

        // 2. Business B connects Meta Cloud API
        $this->actingAs($this->userB)
            ->withHeaders(['X-Business-Id' => $this->businessB->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_beta',
                'waba_id' => 'WABA_ADMIN_DISC',
                'phone_number_id' => 'PHONE_ADMIN_DISC',
            ])->assertStatus(200);

        // Super-admin disconnects Business B
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $adminRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$this->businessB->id}/whatsapp/disconnect");
        $adminRes->assertStatus(200);

        $connB = WhatsAppConnection::where('business_id', $this->businessB->id)->first();
        $this->assertEquals('disconnected', $connB->status);
        $this->assertNull($connB->meta_waba_id);
        $this->assertNull($connB->meta_phone_number_id);
        $this->assertNull($connB->meta_access_token);
        $this->assertNull($connB->phone_number_id);
        $this->assertNull($connB->display_phone_number);
        $this->assertFalse($connB->coex_enabled);
    }

    public function test_repeated_disconnect_is_safe_and_idempotent(): void
    {
        $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_alpha',
                'waba_id' => 'WABA_REPEAT',
                'phone_number_id' => 'PHONE_REPEAT',
            ])->assertStatus(200);

        // Disconnect 1
        $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->deleteJson('/api/v1/whatsapp/connection')
            ->assertStatus(200);

        // Disconnect 2 (repeated)
        $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->deleteJson('/api/v1/whatsapp/connection')
            ->assertStatus(200);

        $connA = WhatsAppConnection::where('business_id', $this->businessA->id)->first();
        $this->assertEquals('disconnected', $connA->status);
        $this->assertNull($connA->meta_waba_id);
    }

    public function test_switch_to_baileys_releases_meta_credentials_cleanly(): void
    {
        $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'token_alpha',
                'waba_id' => 'WABA_SWITCH',
                'phone_number_id' => 'PHONE_SWITCH',
            ])->assertStatus(200);

        // Switch to Baileys
        $switchRes = $this->actingAs($this->userA)
            ->withHeaders(['X-Business-Id' => $this->businessA->id])
            ->postJson('/api/v1/whatsapp/switch-baileys');

        $switchRes->assertStatus(200)
            ->assertJsonPath('transport', 'baileys');

        $connA = WhatsAppConnection::where('business_id', $this->businessA->id)->first();
        $this->assertEquals('baileys', $connA->transport);
        $this->assertEquals('disconnected', $connA->status);
        $this->assertNull($connA->meta_waba_id);
        $this->assertNull($connA->meta_phone_number_id);
        $this->assertNull($connA->meta_access_token);
        $this->assertFalse($connA->coex_enabled);
    }
}
