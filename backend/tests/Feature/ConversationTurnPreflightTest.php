<?php

namespace Tests\Feature;

use App\Domain\Chatbot\DTOs\TurnPreflightResult;
use App\Domain\Chatbot\Services\ConversationTurnClaimManager;
use App\Domain\Chatbot\Services\ConversationTurnPreflightValidator;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationTurnPreflightTest extends TestCase
{
    use RefreshDatabase;

    public function test_blocked_conversation_is_skipped_during_preflight(): void
    {
        $business = Business::create(['name' => 'Preflight Test 1', 'slug' => 'preflight-1', 'is_active' => true]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923000000001']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'handling_mode' => 'ai',
            'status' => 'open',
            'blocked_at' => now(),
        ]);
        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
            'status' => 'received',
            'turn_sequence' => 1,
        ]);

        $validator = app(ConversationTurnPreflightValidator::class);
        $result = $validator->validate($conversation, $message);

        $this->assertTrue($result->shouldSkip());
        $this->assertEquals('conversation_blocked', $result->reason);
    }

    public function test_non_ai_handling_mode_is_skipped_during_preflight(): void
    {
        $business = Business::create(['name' => 'Preflight Test 2', 'slug' => 'preflight-2', 'is_active' => true]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923000000002']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'handling_mode' => 'manual',
            'status' => 'open',
        ]);
        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello agent',
            'status' => 'received',
            'turn_sequence' => 1,
        ]);

        $validator = app(ConversationTurnPreflightValidator::class);
        $result = $validator->validate($conversation, $message);

        $this->assertTrue($result->shouldSkip());
        $this->assertEquals('non_ai_handling_mode', $result->reason);
    }

    public function test_inactive_business_is_skipped_during_preflight(): void
    {
        $business = Business::create(['name' => 'Preflight Test 3', 'slug' => 'preflight-3', 'is_active' => false]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923000000003']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'handling_mode' => 'ai',
            'status' => 'open',
        ]);
        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
            'status' => 'received',
            'turn_sequence' => 1,
        ]);

        $validator = app(ConversationTurnPreflightValidator::class);
        $result = $validator->validate($conversation, $message);

        $this->assertTrue($result->shouldSkip());
        $this->assertEquals('business_inactive', $result->reason);
    }

    public function test_ai_unconfigured_triggers_alert_and_fallback(): void
    {
        $business = Business::create([
            'name' => 'Preflight Test 4',
            'slug' => 'preflight-4',
            'is_active' => true,
            'ai_settings' => ['enabled' => false],
        ]);
        WhatsAppConnection::create([
            'business_id' => $business->id,
            'status' => 'connected',
            'phone_number_id' => '123456789',
        ]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923000000004']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'handling_mode' => 'ai',
            'status' => 'open',
        ]);
        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
            'status' => 'received',
            'turn_sequence' => 1,
        ]);

        $validator = app(ConversationTurnPreflightValidator::class);
        $result = $validator->validate($conversation, $message);

        $this->assertTrue($result->isAlertAndFallback());
        $this->assertEquals('ai_disabled', $result->reason);
        $this->assertNotEmpty($result->fallbackReply);

        // System alert message created
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
        ]);
    }

    public function test_duplicate_turn_is_skipped(): void
    {
        $business = Business::create([
            'name' => 'Preflight Test 5',
            'slug' => 'preflight-5',
            'is_active' => true,
            'plan' => 'Pro',
            'ai_enabled' => true,
            'metadata' => ['ai_active' => true],
        ]);
        WhatsAppConnection::create([
            'business_id' => $business->id,
            'status' => 'connected',
            'phone_number_id' => '123456780',
        ]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923000000005']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'handling_mode' => 'ai',
            'status' => 'open',
        ]);
        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
            'status' => 'received',
            'turn_sequence' => 1,
        ]);

        AiRun::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'status' => 'completed',
            'response' => 'Hi',
        ]);

        $validator = app(ConversationTurnPreflightValidator::class);
        $result = $validator->validate($conversation, $message);

        $this->assertTrue($result->shouldSkip());
        $this->assertEquals('duplicate_turn', $result->reason);
    }

    public function test_eligible_conversation_proceeds(): void
    {
        $business = Business::create([
            'name' => 'Preflight Test 6',
            'slug' => 'preflight-6',
            'is_active' => true,
            'plan' => 'Pro',
            'ai_enabled' => true,
            'metadata' => ['ai_active' => true],
        ]);
        WhatsAppConnection::create([
            'business_id' => $business->id,
            'status' => 'connected',
            'phone_number_id' => '123456781',
        ]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923000000006']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'handling_mode' => 'ai',
            'status' => 'open',
        ]);
        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
            'status' => 'received',
            'turn_sequence' => 1,
        ]);

        $validator = app(ConversationTurnPreflightValidator::class);
        $result = $validator->validate($conversation, $message);

        $this->assertTrue($result->shouldProceed());
        $this->assertFalse($result->shouldSkip());
        $this->assertFalse($result->isAlertAndFallback());
    }

    public function test_turn_claim_manager_claims_and_completes_sequence(): void
    {
        $business = Business::create(['name' => 'Claim Test', 'slug' => 'claim-test', 'is_active' => true]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923000000006']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'last_processed_inbound_sequence' => 0,
        ]);
        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Turn 1',
            'status' => 'received',
            'turn_sequence' => 1,
        ]);

        $manager = app(ConversationTurnClaimManager::class);
        $claim = $manager->claimInboundTurn($conversation, $message);

        $this->assertNotNull($claim);
        $this->assertEquals('claimed', $claim['state']);
        $this->assertEquals(1, $claim['sequence']);
        $this->assertNotEmpty($claim['token']);

        $manager->completeInboundTurnClaim($conversation->id, $claim);

        $conversation->refresh();
        $this->assertEquals(1, $conversation->last_processed_inbound_sequence);
        $this->assertNull($conversation->processing_inbound_sequence);
        $this->assertNull($conversation->inbound_turn_claim_token);
    }
}
