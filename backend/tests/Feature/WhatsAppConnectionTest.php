<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppConnectionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Business $business;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house',
            'type' => 'restaurant',
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->token = $this->user->createToken('test')->plainTextToken;
        \Illuminate\Support\Facades\Event::fake([
            \App\Events\WhatsAppConnectionUpdated::class,
        ]);
    }

    public function test_can_view_and_initialize_whatsapp_connection(): void
    {
        // Mock gateway
        $mockGateway = \Mockery::mock(WhatsAppGateway::class);
        $mockGateway->shouldReceive('connect')
            ->once()
            ->andReturn([
                'status' => 'qr_ready',
                'qr' => 'data:image/png;base64,mock_qr_string',
            ]);
        $this->app->instance(WhatsAppGateway::class, $mockGateway);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/whatsapp/connect');

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'qr_ready')
            ->assertJsonPath('data.qr_code', 'data:image/png;base64,mock_qr_string');

        $this->assertDatabaseHas('whatsapp_connections', [
            'business_id' => $this->business->id,
            'status' => 'qr_ready',
        ]);
    }

    public function test_can_disconnect_whatsapp(): void
    {
        $conn = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $mockGateway = \Mockery::mock(WhatsAppGateway::class);
        $mockGateway->shouldReceive('disconnect')->once()->andReturn(true);
        $this->app->instance(WhatsAppGateway::class, $mockGateway);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->deleteJson('/api/v1/whatsapp/connection');

        $response->assertStatus(200);

        $this->assertDatabaseHas('whatsapp_connections', [
            'business_id' => $this->business->id,
            'status' => 'disconnected',
        ]);
    }

    public function test_cross_tenant_whatsapp_connection_access_denied(): void
    {
        $otherUser = User::factory()->create();
        $otherBusiness = Business::create([
            'name' => 'Pizza Town',
            'slug' => 'pizza-town',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $otherBusiness->id,
            'user_id' => $otherUser->id,
            'role' => 'owner',
        ]);
        $otherToken = $otherUser->createToken('pizza')->plainTextToken;

        // User B attempts to access Business A's connection endpoint
        $response = $this->withHeader('Authorization', "Bearer {$otherToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/whatsapp/connection');

        $response->assertStatus(403);
    }
}
