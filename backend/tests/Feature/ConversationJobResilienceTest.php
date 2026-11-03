<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * A slow or failing bot turn must never be handed to a second worker, and must never leave the
 * customer in silence.
 */
class ConversationJobResilienceTest extends TestCase
{
    use RefreshDatabase;

    private Conversation $conversation;

    private Message $inbound;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendWhatsAppMessage::class]);

        $business = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923001112233']);
        $this->conversation = Conversation::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai',
            'remote_jid' => '923001112233@s.whatsapp.net', 'canonical_reply_jid' => '923001112233@s.whatsapp.net',
        ]);
        $this->inbound = Message::create(['business_id' => $business->id, 'conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'menu', 'status' => 'received']);
    }

    private function job(): ProcessConversationMessage
    {
        return new ProcessConversationMessage((string) $this->conversation->id, (string) $this->inbound->id);
    }

    private function outbound(): \Illuminate\Database\Eloquent\Collection
    {
        return Message::where('conversation_id', $this->conversation->id)->where('direction', 'outbound')->get();
    }

    // ---- Timing: nothing may be handed to a second worker while the first is still running

    public function test_the_job_timeout_is_below_every_queue_retry_after_and_the_lock_outlives_it(): void
    {
        $job = $this->job();

        foreach (['database', 'redis'] as $connection) {
            $this->assertGreaterThan($job->timeout, (int) config("queue.connections.{$connection}.retry_after"), "{$connection} retry_after must exceed the bot job timeout.");
        }
        $this->assertGreaterThan($job->timeout, (int) config('queue.conversation_lock.ttl'), 'The conversation lock must outlive the job.');
        $this->assertTrue($job->failOnTimeout, 'A timed-out turn is failed, not re-run.');
        $this->assertSame(1, $job->maxExceptions);
    }

    public function test_no_job_in_the_app_can_outlive_the_queue_retry_after(): void
    {
        $retryAfter = min((int) config('queue.connections.database.retry_after'), (int) config('queue.connections.redis.retry_after'));

        foreach (glob(app_path('Jobs/*.php')) as $file) {
            $class = 'App\\Jobs\\'.basename($file, '.php');
            $timeout = (new \ReflectionClass($class))->getDefaultProperties()['timeout'] ?? null;
            if ($timeout !== null) {
                $this->assertLessThan($retryAfter, $timeout, "{$class} has a timeout of {$timeout}s but the queue hands a job to another worker after {$retryAfter}s.");
            }
        }
    }

    // ---- Waiting for a busy conversation is retried, not failed

    public function test_a_message_waiting_for_a_busy_conversation_is_put_back_on_the_queue(): void
    {
        Config::set('queue.conversation_lock.wait', 1);
        $lock = Cache::lock("lock:conversation:{$this->conversation->id}", 30);
        $this->assertTrue($lock->get(), 'Another turn is running.');

        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(10);
        $job = $this->job();
        $job->setJob($queueJob);

        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->never())->method('respond');
        $job->handle($engine);

        $this->assertSame(0, $this->outbound()->count(), 'Nothing was answered or failed.');
        $lock->release();
    }

    // ---- A job that fails for good still answers the customer

    public function test_a_failed_job_sends_the_fallback_flags_the_chat_and_closes_the_run(): void
    {
        $run = AiRun::create(['business_id' => $this->conversation->business_id, 'conversation_id' => $this->conversation->id, 'message_id' => $this->inbound->id, 'status' => 'running']);

        $this->job()->failed(new RuntimeException('boom'));

        $reply = $this->outbound()->sole();
        $this->assertSame((string) Config::get('agent.kernel.fallback_reply'), $reply->content);
        $this->assertSame((string) $this->inbound->id, $reply->metadata['source_message_id']);
        $this->assertSame('needs_attention', $this->conversation->fresh()->ai_status);
        $this->assertSame('failed', $run->fresh()->status);
        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    public function test_a_failed_job_does_not_answer_twice(): void
    {
        Message::create([
            'business_id' => $this->conversation->business_id, 'conversation_id' => $this->conversation->id, 'direction' => 'outbound', 'sender_type' => 'ai',
            'content' => 'Already replied', 'status' => 'sent', 'metadata' => ['source_message_id' => (string) $this->inbound->id],
        ]);

        $this->job()->failed(new RuntimeException('after the reply'));

        $this->assertSame(1, $this->outbound()->count());
        $this->assertSame('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_a_failed_job_respects_human_takeover(): void
    {
        $this->conversation->update(['handling_mode' => 'human']);

        $this->job()->failed(new RuntimeException('boom'));

        $this->assertSame(0, $this->outbound()->count(), 'A conversation a human has taken over gets no automatic reply.');
        $this->assertSame('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_a_failed_job_for_a_missing_conversation_does_not_throw(): void
    {
        $job = new ProcessConversationMessage('00000000-0000-0000-0000-000000000000', (string) $this->inbound->id);

        $job->failed(new RuntimeException('gone'));

        $this->assertTrue(true);
    }
}
