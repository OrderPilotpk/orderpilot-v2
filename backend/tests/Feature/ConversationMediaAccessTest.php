<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ConversationMediaAccessTest extends TestCase
{
    use RefreshDatabase;

    protected Business $businessA;
    protected Business $businessB;
    protected User $userA;
    protected User $userB;
    protected string $tokenA;
    protected string $tokenB;
    protected Conversation $conversationA;
    protected Message $messageA;
    protected string $testFilePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->businessA = Business::create([
            'name' => 'Tenant A',
            'slug' => 'tenant-a',
            'type' => 'restaurant',
            'features' => [
                'baileys_gateway' => true,
                'meta_cloud_api' => true,
            ],
        ]);

        $this->businessB = Business::create([
            'name' => 'Tenant B',
            'slug' => 'tenant-b',
            'type' => 'restaurant',
            'features' => [
                'baileys_gateway' => true,
                'meta_cloud_api' => true,
            ],
        ]);

        $this->userA = User::factory()->create([
            'name' => 'User A',
        ]);
        BusinessMember::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->userA->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        $this->tokenA = $this->userA->createToken('test_a')->plainTextToken;

        $this->userB = User::factory()->create([
            'name' => 'User B',
        ]);
        BusinessMember::create([
            'business_id' => $this->businessB->id,
            'user_id' => $this->userB->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        $this->tokenB = $this->userB->createToken('test_b')->plainTextToken;

        $customerA = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Customer A',
            'phone' => '923001112233',
        ]);

        $this->conversationA = Conversation::create([
            'business_id' => $this->businessA->id,
            'customer_id' => $customerA->id,
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        // Create test media file in private storage
        $relativePath = 'voice_notes/test_voice_note_123.ogg';
        $fullDir = storage_path('app/private/voice_notes');
        if (! File::exists($fullDir)) {
            File::makeDirectory($fullDir, 0755, true);
        }
        $this->testFilePath = storage_path("app/private/{$relativePath}");
        File::put($this->testFilePath, "OGG_TEST_AUDIO_DATA_PAYLOAD");

        $this->messageA = Message::create([
            'business_id' => $this->businessA->id,
            'conversation_id' => $this->conversationA->id,
            'whatsapp_message_id' => 'WA_MEDIA_TEST_001',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'audio',
            'content' => 'Voice message',
            'metadata' => [
                'media_path' => $relativePath,
            ],
            'status' => 'received',
        ]);
    }

    protected function tearDown(): void
    {
        if (File::exists($this->testFilePath)) {
            File::delete($this->testFilePath);
        }

        parent::tearDown();
    }

    /**
     * F13 Security: Query parameter bearer token must be rejected.
     */
    public function test_query_parameter_bearer_token_is_rejected(): void
    {
        // Unauthenticated request with ?token is rejected by auth middleware
        $unauthRes = $this->get("/api/v1/conversations/{$this->conversationA->id}/messages/{$this->messageA->id}/media?token={$this->tokenA}");
        $unauthRes->assertStatus(401);

        // Authenticated request attempting to pass token query param is explicitly rejected by controller
        $authRes = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
            ->withHeader('X-Business-Id', $this->businessA->id)
            ->get("/api/v1/conversations/{$this->conversationA->id}/messages/{$this->messageA->id}/media?token={$this->tokenA}");

        $authRes->assertStatus(401);
        $authRes->assertJsonFragment([
            'code' => 'BEARER_TOKEN_IN_URL_REJECTED',
        ]);
    }

    /**
     * F13 Security: Query parameter api_token must also be rejected.
     */
    public function test_query_parameter_api_token_is_rejected(): void
    {
        $res = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
            ->withHeader('X-Business-Id', $this->businessA->id)
            ->get("/api/v1/conversations/{$this->conversationA->id}/messages/{$this->messageA->id}/media?api_token={$this->tokenA}");

        $res->assertStatus(401);
        $res->assertJsonFragment([
            'code' => 'BEARER_TOKEN_IN_URL_REJECTED',
        ]);
    }

    /**
     * Authorized request using standard Authorization header streams media.
     */
    public function test_authorized_request_with_header_streams_media(): void
    {
        $res = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
            ->withHeader('X-Business-Id', $this->businessA->id)
            ->get("/api/v1/conversations/{$this->conversationA->id}/messages/{$this->messageA->id}/media");

        $res->assertStatus(200);
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertEquals('OGG_TEST_AUDIO_DATA_PAYLOAD', file_get_contents($res->getFile()->getPathname()));
    }

    /**
     * Cross-tenant access is strictly forbidden.
     */
    public function test_cross_tenant_media_access_is_denied(): void
    {
        $res = $this->withHeader('Authorization', "Bearer {$this->tokenB}")
            ->withHeader('X-Business-Id', $this->businessB->id)
            ->get("/api/v1/conversations/{$this->conversationA->id}/messages/{$this->messageA->id}/media");

        $res->assertStatus(404);
    }

    /**
     * Directory traversal attempt in media path fails closed.
     */
    public function test_directory_traversal_in_media_path_is_rejected(): void
    {
        $traversalMsg = Message::create([
            'business_id' => $this->businessA->id,
            'conversation_id' => $this->conversationA->id,
            'whatsapp_message_id' => 'WA_MEDIA_TEST_TRAVERSAL',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'document',
            'content' => 'Doc',
            'metadata' => [
                'media_path' => '../../../../etc/passwd',
            ],
            'status' => 'received',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
            ->withHeader('X-Business-Id', $this->businessA->id)
            ->get("/api/v1/conversations/{$this->conversationA->id}/messages/{$traversalMsg->id}/media");

        $res->assertStatus(400);
        $res->assertJsonFragment([
            'code' => 'INVALID_MEDIA_PATH',
        ]);
    }
}
