<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ConversationsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    private Customer $customer;

    private Conversation $conversation;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Grill Station',
            'slug' => 'grill-station',
            'type' => 'restaurant',
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);

        $this->token = $this->user->createToken('test')->plainTextToken;

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Fahad Mustafa',
            'phone' => '+923001234567',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'unread_count' => 2,
        ]);

        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Is delivery available to Clifton?',
            'status' => 'received',
        ]);
    }

    public function test_can_list_conversations_with_frontend_shape(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations');

        $response->assertStatus(200)
            ->assertJsonPath('data.0.customerName', 'Fahad Mustafa')
            ->assertJsonPath('data.0.isAiHandled', true)
            ->assertJsonPath('data.0.isTakeoverActive', false)
            ->assertJsonPath('data.0.messages.0.content', 'Is delivery available to Clifton?');
    }

    public function test_can_send_manual_operator_message(): void
    {
        Queue::fake();
        $this->conversation->update(['handling_mode' => 'human']);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => 'Yes! Delivery is free for orders over 1,000 PKR.',
                'sender' => 'operator',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.content', 'Yes! Delivery is free for orders over 1,000 PKR.')
            ->assertJsonPath('data.sender', 'operator');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'content' => 'Yes! Delivery is free for orders over 1,000 PKR.',
            'direction' => 'outbound',
            'sender_type' => 'operator',
        ]);

        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    public function test_cross_tenant_conversation_access_denied(): void
    {
        // Another business and user
        $otherUser = User::factory()->create();
        $otherBusiness = Business::create([
            'name' => 'Other Business',
            'slug' => 'other-business',
            'type' => 'salon',
        ]);
        BusinessMember::create([
            'business_id' => $otherBusiness->id,
            'user_id' => $otherUser->id,
            'role' => 'owner',
        ]);
        $otherToken = $otherUser->createToken('other')->plainTextToken;

        // Try to access Business A's conversation with Business B credentials
        $response = $this->withHeader('Authorization', "Bearer {$otherToken}")
            ->withHeader('X-Business-Id', $otherBusiness->id)
            ->getJson("/api/v1/conversations/{$this->conversation->id}");

        $response->assertStatus(404);

        // Try to send message to Business A's conversation
        $sendResponse = $this->withHeader('Authorization', "Bearer {$otherToken}")
            ->withHeader('X-Business-Id', $otherBusiness->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => 'Malicious payload',
                'sender' => 'operator',
            ]);

        $sendResponse->assertStatus(404);
    }

    public function test_can_takeover_and_return_to_ai(): void
    {
        // 1. Takeover
        $takeoverRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/takeover");

        $takeoverRes->assertStatus(200)
            ->assertJsonPath('data.isTakeoverActive', true)
            ->assertJsonPath('data.isAiHandled', false);

        $this->assertDatabaseHas('conversations', [
            'id' => $this->conversation->id,
            'handling_mode' => 'human',
        ]);

        // 2. Return to AI
        $returnRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/return-to-ai");

        $returnRes->assertStatus(200)
            ->assertJsonPath('data.isTakeoverActive', false)
            ->assertJsonPath('data.isAiHandled', true);

        $this->assertDatabaseHas('conversations', [
            'id' => $this->conversation->id,
            'handling_mode' => 'ai',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'message_type' => 'system_event',
            'content' => 'Restaurant team took over this conversation',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'message_type' => 'system_event',
            'content' => 'Restaurant team returned conversation to AI',
        ]);
    }

    public function test_can_pause_and_resume_ai(): void
    {
        // 1. Pause AI
        $pauseRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/pause-ai");

        $pauseRes->assertStatus(200)
            ->assertJsonPath('data.isAiPaused', true)
            ->assertJsonPath('data.isAiHandled', false)
            ->assertJsonPath('data.isTakeoverActive', false)
            ->assertJsonPath('data.handlingMode', 'ai_paused');

        $this->assertDatabaseHas('conversations', [
            'id' => $this->conversation->id,
            'handling_mode' => 'ai_paused',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'message_type' => 'system_event',
            'content' => 'AI paused by restaurant team',
        ]);

        // 2. Resume AI
        $resumeRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/resume-ai");

        $resumeRes->assertStatus(200)
            ->assertJsonPath('data.isAiPaused', false)
            ->assertJsonPath('data.isAiHandled', true)
            ->assertJsonPath('data.isTakeoverActive', false)
            ->assertJsonPath('data.handlingMode', 'ai');

        $this->assertDatabaseHas('conversations', [
            'id' => $this->conversation->id,
            'handling_mode' => 'ai',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'message_type' => 'system_event',
            'content' => 'AI resumed handling this conversation',
        ]);
    }

    public function test_can_mark_conversation_as_read(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/read");

        $response->assertStatus(200);

        $this->assertDatabaseHas('conversations', [
            'id' => $this->conversation->id,
            'unread_count' => 0,
        ]);
    }

    public function test_disconnected_connection_blocks_send_job(): void
    {
        // Connection is disconnected
        $connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'status' => 'disconnected',
            'transport' => 'baileys',
        ]);

        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_msg_fail_test',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Will fail because disconnected',
            'status' => 'queued',
        ]);

        $mockGateway = \Mockery::mock(WhatsAppGateway::class);
        $mockGateway->shouldNotReceive('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->phone,
            'Will fail because disconnected',
            ['client_message_id' => 'client_msg_fail_test']
        );

        $job->handle($mockGateway);

        $message->refresh();
        $this->assertEquals('failed', $message->status);
    }
}
