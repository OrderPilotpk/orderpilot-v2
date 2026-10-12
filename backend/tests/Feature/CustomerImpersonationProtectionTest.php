<?php

namespace Tests\Feature;

use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CustomerImpersonationProtectionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    private Customer $customer;

    private Conversation $realConversation;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Karachi Biryani House',
            'slug' => 'karachi-biryani-house',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);

        $this->token = $this->user->createToken('test')->plainTextToken;

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Tariq Road Customer',
            'phone' => '+923009999999',
            'whatsapp_jid' => '923009999999@s.whatsapp.net',
        ]);

        $this->realConversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923009999999@s.whatsapp.net',
            'canonical_reply_jid' => '923009999999@s.whatsapp.net',
            'status' => 'open',
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
            'unread_count' => 1,
            'last_message_at' => now()->subMinutes(10),
            'last_message_preview' => 'Previous customer message',
            'metadata' => [
                'transport' => 'baileys',
                'is_test' => false,
                'pending_clarification' => ['item' => 'Biryani', 'qty' => 2],
                'ai_session_started_at' => now()->subMinutes(30)->toIso8601String(),
            ],
        ]);
    }

    /**
     * TEST 1: Real WhatsApp/customer conversation cannot use as_customer=true.
     * Expects 403 rejection, no message created, no ProcessConversationMessage dispatched, cart/order unchanged.
     */
    public function test_real_conversation_cannot_use_as_customer_simulation(): void
    {
        Queue::fake();

        // Create initial cart and record order count
        $cart = Cart::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->realConversation->id,
            'status' => 'active',
            'items_count' => 1,
            'total' => 500,
        ]);
        $initialOrderCount = RestaurantOrder::count();
        $initialMessageCount = Message::where('conversation_id', $this->realConversation->id)->count();

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->realConversation->id}/messages", [
                'as_customer' => true,
                'content' => '2 chicken biryani add kardo',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'CUSTOMER_IMPERSONATION_PROHIBITED');

        // Verify no fake inbound message was created
        $this->assertEquals(
            $initialMessageCount,
            Message::where('conversation_id', $this->realConversation->id)->count()
        );
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $this->realConversation->id,
            'content' => '2 chicken biryani add kardo',
        ]);

        // Verify ProcessConversationMessage was NOT dispatched
        Queue::assertNotPushed(ProcessConversationMessage::class);

        // Verify cart and order state are unchanged
        $cart->refresh();
        $this->assertEquals('active', $cart->status);
        $this->assertEquals(500, $cart->total);
        $this->assertEquals($initialOrderCount, RestaurantOrder::count());
    }

    /**
     * TEST 1b: Real conversation rejects sender=customer impersonation.
     */
    public function test_real_conversation_cannot_use_sender_customer_impersonation(): void
    {
        Queue::fake();

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->realConversation->id}/messages", [
                'sender' => 'customer',
                'content' => 'Impersonating via sender field',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'CUSTOMER_IMPERSONATION_PROHIBITED');

        Queue::assertNotPushed(ProcessConversationMessage::class);
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $this->realConversation->id,
            'content' => 'Impersonating via sender field',
        ]);
    }

    /**
     * TEST 2: Legitimate test conversation can still simulate customer input.
     * Inbound test message created, AI test pipeline dispatched, tagged with test metadata.
     */
    public function test_legitimate_test_conversation_can_simulate_customer_input(): void
    {
        Queue::fake();

        $conversationService = app(ConversationService::class);
        $testConversation = $conversationService->createTestConversation($this->business->id);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$testConversation->id}/messages", [
                'as_customer' => true,
                'content' => 'Testing bot: 1 zinger burger chahiye',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.sender', 'customer')
            ->assertJsonPath('data.senderName', 'Test Customer')
            ->assertJsonPath('data.content', 'Testing bot: 1 zinger burger chahiye')
            ->assertJsonPath('data.status', 'delivered');

        // Inbound message persisted with correct sender and test metadata
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $testConversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Testing bot: 1 zinger burger chahiye',
        ]);

        $createdMessage = Message::where('conversation_id', $testConversation->id)
            ->where('content', 'Testing bot: 1 zinger burger chahiye')
            ->first();

        $this->assertNotNull($createdMessage);
        $this->assertTrue($createdMessage->metadata['simulated'] ?? false);
        $this->assertTrue($createdMessage->metadata['is_test'] ?? false);
        $this->assertEquals('test', $createdMessage->metadata['transport'] ?? null);

        // ProcessConversationMessage dispatched for test conversation
        Queue::assertPushed(ProcessConversationMessage::class, function ($job) use ($testConversation, $createdMessage) {
            return $job->conversationId === $testConversation->id && $job->messageId === $createdMessage->id;
        });
    }

    /**
     * TEST 3: Normal staff/operator outbound reply to a real conversation still works.
     * Saved as outbound operator message, dispatches SendWhatsAppMessage to real customer.
     */
    public function test_normal_operator_reply_to_real_conversation_succeeds(): void
    {
        Queue::fake();
        $this->realConversation->update(['handling_mode' => 'human']);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->realConversation->id}/messages", [
                'content' => 'Aapka order 30 mins mein ready ho jayega.',
                'sender' => 'operator',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.sender', 'operator')
            ->assertJsonPath('data.senderName', 'Staff Operator')
            ->assertJsonPath('data.content', 'Aapka order 30 mins mein ready ho jayega.')
            ->assertJsonPath('data.status', 'queued');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->realConversation->id,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Aapka order 30 mins mein ready ho jayega.',
        ]);

        Queue::assertPushed(SendWhatsAppMessage::class, function ($job) {
            return $job->businessId === $this->business->id
                && $job->toPhone === '923009999999@s.whatsapp.net'
                && $job->content === 'Aapka order 30 mins mein ready ho jayega.';
        });
    }

    /**
     * TEST 4: Rejected impersonation attempt does not modify handling_mode, AI status,
     * pending clarification, active cart, or conversation session markers.
     */
    public function test_rejected_impersonation_leaves_state_completely_intact(): void
    {
        Queue::fake();

        $origHandlingMode = $this->realConversation->handling_mode;
        $origAiStatus = $this->realConversation->ai_status;
        $origUnreadCount = $this->realConversation->unread_count;
        $origLastPreview = $this->realConversation->last_message_preview;
        $origLastAt = $this->realConversation->last_message_at->toIso8601String();
        $origMetadata = $this->realConversation->metadata;

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->realConversation->id}/messages", [
                'as_customer' => true,
                'content' => 'Malicious impersonation payload',
            ]);

        $response->assertStatus(403);

        $this->realConversation->refresh();

        $this->assertEquals($origHandlingMode, $this->realConversation->handling_mode);
        $this->assertEquals($origAiStatus, $this->realConversation->ai_status);
        $this->assertEquals($origUnreadCount, $this->realConversation->unread_count);
        $this->assertEquals($origLastPreview, $this->realConversation->last_message_preview);
        $this->assertEquals($origLastAt, $this->realConversation->last_message_at->toIso8601String());
        $this->assertEquals($origMetadata, $this->realConversation->metadata);
        $this->assertEquals(['item' => 'Biryani', 'qty' => 2], $this->realConversation->metadata['pending_clarification']);
    }

    /**
     * TEST 5: Tenant isolation remains intact.
     * User from Tenant B cannot access or send messages to Tenant A's conversation.
     */
    public function test_tenant_isolation_remains_intact(): void
    {
        $tenantB = Business::create([
            'name' => 'Lahore Karahi House',
            'slug' => 'lahore-karahi-house',
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        $userB = User::factory()->create();
        BusinessMember::create([
            'business_id' => $tenantB->id,
            'user_id' => $userB->id,
            'role' => 'owner',
        ]);
        $tokenB = $userB->createToken('test-b')->plainTextToken;

        // Attacking tenant A's conversation from tenant B
        $response = $this->withHeader('Authorization', "Bearer {$tokenB}")
            ->withHeader('X-Business-Id', $tenantB->id)
            ->postJson("/api/v1/conversations/{$this->realConversation->id}/messages", [
                'as_customer' => true,
                'content' => 'Cross tenant exploit',
            ]);

        $response->assertStatus(404);
    }

    /**
     * TEST 6: Substring or ordinary request fields cannot accidentally activate customer simulation.
     * Content mentioning as_customer or as_customer=false still routes to normal operator messaging.
     */
    public function test_substring_or_false_fields_do_not_activate_simulation(): void
    {
        Queue::fake();
        $this->realConversation->update(['handling_mode' => 'human']);

        // Substring inside content should send normal operator message
        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->realConversation->id}/messages", [
                'content' => 'Checking if as_customer substring causes issues',
                'sender' => 'operator',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.sender', 'operator');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->realConversation->id,
            'content' => 'Checking if as_customer substring causes issues',
            'direction' => 'outbound',
            'sender_type' => 'operator',
        ]);

        // Explicit as_customer=false should NOT trigger 403, should send operator message
        $responseFalse = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->realConversation->id}/messages", [
                'content' => 'Message with as_customer=false flag',
                'as_customer' => false,
                'sender' => 'operator',
            ]);

        $responseFalse->assertStatus(201)
            ->assertJsonPath('data.sender', 'operator');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->realConversation->id,
            'content' => 'Message with as_customer=false flag',
            'direction' => 'outbound',
            'sender_type' => 'operator',
        ]);
    }

    /**
     * TEST 7: Domain-level defense in depth.
     * Invoking simulateCustomerMessage() on a real conversation throws DomainException.
     */
    public function test_domain_level_defense_in_depth_throws_exception_on_real_conversation(): void
    {
        $conversationService = app(ConversationService::class);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Customer simulation is strictly restricted to test conversations.');

        $conversationService->simulateCustomerMessage(
            $this->realConversation,
            'Direct domain call attempt'
        );
    }

    /**
     * TEST 8: Test conversation allows operator reply without dispatching WhatsApp send.
     */
    public function test_test_conversation_allows_operator_message(): void
    {
        Queue::fake();

        $conversationService = app(ConversationService::class);
        $testConversation = $conversationService->createTestConversation($this->business->id);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$testConversation->id}/messages", [
                'content' => 'Operator testing response in sandbox',
                'sender' => 'operator',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.sender', 'operator')
            ->assertJsonPath('data.status', 'sent');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $testConversation->id,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Operator testing response in sandbox',
        ]);

        // SendWhatsAppMessage is NOT dispatched for test conversations
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }
}
