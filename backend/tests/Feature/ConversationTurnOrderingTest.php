<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ConversationTurnOrderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_sequenced_turn_history_excludes_future_inbound_messages_and_preserves_legacy_history(): void
    {
        $business = Business::create(['name' => 'Turn History Cafe', 'slug' => 'turn-history-cafe', 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Ali', 'phone' => '+923001234568']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'handling_mode' => 'ai', 'status' => 'open', 'metadata' => ['ai_session_started_at' => now()->subMinutes(2)->toIso8601String()]]);
        Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'legacy earlier context', 'status' => 'received', 'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute()]);
        Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'first sequenced context', 'status' => 'received', 'turn_sequence' => 1]);
        $current = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'current turn', 'status' => 'received', 'turn_sequence' => 2]);
        Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'future secret turn', 'status' => 'received', 'turn_sequence' => 3]);

        $capturedHistory = [];
        $runtime = $this->createMock(AgentRuntime::class);
        $runtime->method('run')->willReturnCallback(function ($instruction, $history) use (&$capturedHistory) {
            $capturedHistory = $history;
            return ['success' => true, 'reply' => 'Acknowledged.', 'handoff_required' => false, 'intent' => 'general_query', 'confidence' => 1, 'used_tools' => [], 'tool_traces' => []];
        });

        (new NativeChatbotEngine($runtime, app(AiProfileResolver::class)))->respond($conversation->fresh(['business', 'customer']), $current);

        $history = collect($capturedHistory)->pluck('text')->all();
        $this->assertContains('legacy earlier context', $history);
        $this->assertContains('first sequenced context', $history);
        $this->assertNotContains('future secret turn', $history);
    }

    public function test_sequence_cursor_replaces_timestamp_stale_detection_for_new_turns(): void
    {
        $business = Business::create(['name' => 'Stale Cursor Cafe', 'slug' => 'stale-cursor-cafe', 'type' => 'restaurant']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Sara', 'phone' => '+923001234569']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'last_processed_inbound_sequence' => 2]);
        $completed = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'completed', 'status' => 'received', 'turn_sequence' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $next = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'next', 'status' => 'received', 'turn_sequence' => 3, 'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute()]);
        $method = new \ReflectionMethod(ProcessConversationMessage::class, 'isStaleTurn');
        $method->setAccessible(true);
        $job = new ProcessConversationMessage($conversation->id, $completed->id);

        $this->assertTrue($method->invoke($job, $conversation, $completed));
        $this->assertFalse($method->invoke($job, $conversation, $next));
    }

    public function test_a_deferred_fifo_turn_uses_a_fresh_queue_record_without_changing_the_message_identity(): void
    {
        Queue::fake();

        $business = Business::create(['name' => 'Deferred Turn Cafe', 'slug' => 'deferred-turn-cafe', 'type' => 'restaurant']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Hina', 'phone' => '+923001234570']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'handling_mode' => 'ai',
            'status' => 'open',
            'last_processed_inbound_sequence' => 0,
        ]);
        $laterTurn = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'second message',
            'status' => 'received',
            'turn_sequence' => 2,
        ]);

        (new ProcessConversationMessage($conversation->id, $laterTurn->id))
            ->handle($this->createMock(\App\Domain\AI\Contracts\ChatbotEngine::class));

        Queue::assertPushed(ProcessConversationMessage::class, function (ProcessConversationMessage $job) use ($conversation, $laterTurn): bool {
            return $job->conversationId === (string) $conversation->id
                && $job->messageId === (string) $laterTurn->id
                && $job->delay !== null;
        });
        $this->assertSame(0, $conversation->fresh()->last_processed_inbound_sequence);
    }

    public function test_a_later_turn_requeues_the_oldest_missing_turn_after_a_crashed_worker_lease(): void
    {
        Queue::fake();

        $business = Business::create(['name' => 'Lease Recovery Cafe', 'slug' => 'lease-recovery-cafe', 'type' => 'restaurant']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Bilal', 'phone' => '+923001234571']);
        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'handling_mode' => 'ai',
            'status' => 'open',
            'last_processed_inbound_sequence' => 0,
            'processing_inbound_sequence' => 1,
            'inbound_turn_claim_token' => 'stale-token',
            'inbound_turn_lease_until' => now()->subMinute(),
        ]);
        $missing = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'first', 'status' => 'received', 'turn_sequence' => 1]);
        $later = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'second', 'status' => 'received', 'turn_sequence' => 2]);

        (new ProcessConversationMessage($conversation->id, $later->id))
            ->handle($this->createMock(\App\Domain\AI\Contracts\ChatbotEngine::class));

        Queue::assertPushed(ProcessConversationMessage::class, function (ProcessConversationMessage $job) use ($conversation, $missing): bool {
            return $job->conversationId === (string) $conversation->id
                && $job->messageId === (string) $missing->id;
        });
        Queue::assertPushed(ProcessConversationMessage::class, function (ProcessConversationMessage $job) use ($conversation, $later): bool {
            return $job->conversationId === (string) $conversation->id
                && $job->messageId === (string) $later->id
                && $job->delay !== null;
        });
    }
}
