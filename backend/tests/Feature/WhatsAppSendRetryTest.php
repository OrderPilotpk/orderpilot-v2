<?php

namespace Tests\Feature;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\FakeWhatsAppGateway;
use Tests\TestCase;

/**
 * A reply that fails for a temporary reason is tried again; one that cannot be delivered is marked
 * failed and flagged, so a customer is never silently left without an answer.
 */
class WhatsAppSendRetryTest extends TestCase
{
    use RefreshDatabase;

    private const RETRYABLE = ['success' => false, 'status_code' => 503, 'error' => 'meta down', 'retryable' => true];

    private const PERMANENT = ['success' => false, 'status_code' => 401, 'error' => 'bad token', 'retryable' => false];

    private Conversation $conversation;

    private string $businessId;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $business = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
        $business->setFeatureOverride('meta_cloud_api', true);
        $business->save();
        $this->businessId = (string) $business->id;
        WhatsAppConnection::create([
            'business_id' => $business->id, 'session_id' => $this->businessId, 'transport' => 'meta_cloud', 'meta_waba_id' => 'waba_retry',
            'meta_phone_number_id' => 'pn_retry', 'phone_number_id' => 'pn_retry', 'meta_access_token' => 'token_retry', 'display_phone_number' => '+920000000000', 'status' => 'connected',
        ]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+923001112233']);
        $this->conversation = Conversation::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai',
            'remote_jid' => '923001112233@s.whatsapp.net', 'canonical_reply_jid' => '923001112233@s.whatsapp.net',
        ]);
    }

    private function gateway(array ...$results): FakeWhatsAppGateway
    {
        $gateway = new FakeWhatsAppGateway($results);
        $this->app->instance(WhatsAppGateway::class, $gateway);

        return $gateway;
    }

    private function message(string $sender = 'ai', array $metadata = [], string $status = 'queued'): Message
    {
        return Message::create([
            'business_id' => $this->businessId, 'conversation_id' => $this->conversation->id, 'direction' => 'outbound', 'sender_type' => $sender,
            'content' => 'hello', 'status' => $status, 'client_message_id' => (string) Str::uuid(), 'metadata' => $metadata,
        ]);
    }

    /** Runs the send job as the given attempt; $expectedRelease is the delay it must hand the job back with, or null. */
    private function send(Message $message, int $attempt, ?int $expectedRelease): void
    {
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('attempts')->andReturn($attempt);
        $expectedRelease === null ? $queueJob->shouldNotReceive('release') : $queueJob->shouldReceive('release')->once()->with($expectedRelease);

        $job = new SendWhatsAppMessage($this->businessId, '+923001112233', 'hello', [
            'message_id' => (string) $message->id, 'client_message_id' => $message->client_message_id, 'conversation_id' => (string) $this->conversation->id, 'to_jid' => '923001112233@s.whatsapp.net',
        ]);
        $job->setJob($queueJob);
        $job->handle(app(WhatsAppGateway::class));
    }

    // ---- What counts as temporary (the Meta gateway)

    public function test_rate_limits_meta_errors_and_connection_failures_are_retryable_the_rest_are_not(): void
    {
        $connection = new WhatsAppConnection(['meta_phone_number_id' => 'pn', 'meta_access_token' => 'tok', 'transport' => 'meta_cloud']);
        $gateway = app(MetaCloudGateway::class);

        // One fake whose answer is switched per call (a second Http::fake() would not replace the first).
        $answer = 200;
        Http::fake(['graph.facebook.com/*' => function () use (&$answer) {
            if ($answer === 'timeout') {
                throw new ConnectionException('timed out');
            }

            return $answer === 200
                ? Http::response(['messages' => [['id' => 'wamid.ok']]], 200)
                : Http::response(['error' => ['message' => 'x', 'code' => 100]], $answer);
        }]);

        foreach ([429 => true, 500 => true, 503 => true, 400 => false, 401 => false, 403 => false, 404 => false] as $status => $retryable) {
            $answer = $status;
            $result = $gateway->sendMessage($connection, '923001112233', 'hi');

            $this->assertFalse($result['success'], (string) $status);
            $this->assertSame($retryable, $result['retryable'], "HTTP {$status}");
            $this->assertSame($status, $result['status_code']);
        }

        $answer = 'timeout';
        $this->assertTrue($gateway->sendMessage($connection, '923001112233', 'hi')['retryable'], 'A timeout or connection failure is retryable.');

        $answer = 200;
        $ok = $gateway->sendMessage($connection, '923001112233', 'hi');
        $this->assertTrue($ok['success']);
        $this->assertSame('wamid.ok', $ok['message_id']);
    }

    // ---- The job

    public function test_a_temporary_failure_keeps_the_message_queued_and_hands_the_job_back_with_the_backoff(): void
    {
        $this->gateway(self::RETRYABLE);
        $message = $this->message();

        $this->send($message, attempt: 1, expectedRelease: 2);

        $this->assertSame('queued', $message->fresh()->status, 'Not failed while a retry is pending.');
        $this->assertNotSame('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_the_backoff_grows_with_each_attempt(): void
    {
        $this->gateway(self::RETRYABLE);

        $this->send($this->message(), attempt: 2, expectedRelease: 5);
    }

    public function test_after_the_last_attempt_the_message_fails_and_the_chat_is_flagged(): void
    {
        $this->gateway(self::RETRYABLE);
        $message = $this->message();

        $this->send($message, attempt: 3, expectedRelease: null);

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame('gateway_send_failed', $message->fresh()->metadata['failure_reason']);
        $this->assertSame('meta down', $message->fresh()->metadata['gateway_error']);
        $this->assertSame('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_a_failure_that_will_not_change_fails_at_once_and_flags_the_chat(): void
    {
        $gateway = $this->gateway(self::PERMANENT);
        $message = $this->message();

        $this->send($message, attempt: 1, expectedRelease: null);

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame('needs_attention', $this->conversation->fresh()->ai_status);
        $this->assertCount(1, $gateway->sent, 'No second attempt for a bad token.');
    }

    public function test_a_failed_operator_message_is_not_flagged_as_a_bot_problem(): void
    {
        $this->gateway(self::PERMANENT);
        $message = $this->message(sender: 'operator');

        $this->send($message, attempt: 1, expectedRelease: null);

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertNotSame('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_a_successful_send_is_unchanged(): void
    {
        $this->gateway(FakeWhatsAppGateway::accepted());
        $message = $this->message();

        $this->send($message, attempt: 1, expectedRelease: null);

        $this->assertSame('sent', $message->fresh()->status);
        $this->assertNotSame('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_a_disconnected_whatsapp_connection_flags_the_chat(): void
    {
        $this->gateway(FakeWhatsAppGateway::accepted());
        WhatsAppConnection::where('business_id', $this->businessId)->update(['status' => 'disconnected', 'meta_phone_number_id' => null]);
        $message = $this->message();

        $this->send($message, attempt: 1, expectedRelease: null);

        $this->assertSame('whatsapp_disconnected', $message->fresh()->metadata['failure_reason']);
        $this->assertSame('needs_attention', $this->conversation->fresh()->ai_status);
    }

    // ---- A message that follows a checkout summary waits for the summary's retry

    public function test_a_message_after_a_summary_that_is_still_being_retried_waits(): void
    {
        $this->gateway(FakeWhatsAppGateway::accepted());
        $summary = $this->message(status: 'queued');
        $question = $this->message(metadata: ['requires_sent_message_ids' => [(string) $summary->id]]);

        $this->send($question, attempt: 1, expectedRelease: 2);

        $this->assertSame('queued', $question->fresh()->status);
    }

    public function test_a_message_after_a_summary_that_failed_is_suppressed(): void
    {
        $gateway = $this->gateway(FakeWhatsAppGateway::accepted());
        $summary = $this->message(status: 'failed');
        $question = $this->message(metadata: ['requires_sent_message_ids' => [(string) $summary->id]]);

        $this->send($question, attempt: 1, expectedRelease: null);

        $this->assertSame('failed', $question->fresh()->status);
        $this->assertSame('prerequisite_message_not_sent', $question->fresh()->metadata['failure_reason']);
        $this->assertCount(0, $gateway->sent, 'The customer is never asked to confirm a summary they did not receive.');
    }

    public function test_a_message_after_a_summary_that_never_got_sent_is_suppressed_on_the_last_attempt(): void
    {
        $gateway = $this->gateway(FakeWhatsAppGateway::accepted());
        $summary = $this->message(status: 'queued');
        $question = $this->message(metadata: ['requires_sent_message_ids' => [(string) $summary->id]]);

        $this->send($question, attempt: 3, expectedRelease: null);

        $this->assertSame('prerequisite_message_not_sent', $question->fresh()->metadata['failure_reason']);
        $this->assertCount(0, $gateway->sent);
    }

    public function test_a_message_after_a_summary_that_was_sent_goes_out(): void
    {
        $gateway = $this->gateway(FakeWhatsAppGateway::accepted());
        $summary = $this->message(status: 'sent');
        $question = $this->message(metadata: ['requires_sent_message_ids' => [(string) $summary->id]]);

        $this->send($question, attempt: 1, expectedRelease: null);

        $this->assertSame('sent', $question->fresh()->status);
        $this->assertCount(1, $gateway->sent);
    }
}
