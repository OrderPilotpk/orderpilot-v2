<?php

namespace Tests\Feature;

use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppGatewayEvent;
use App\Services\GatewayEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** WA-001 / WA-003: one failure must not lose a customer's WhatsApp message. */
class WhatsAppDeliveryReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create([
            'name' => 'Burger Bar', 'slug' => 'burger-bar-rel', 'type' => 'restaurant', 'plan' => 'Pro', 'ai_enabled' => true,
        ]);
        WhatsAppConnection::create([
            'business_id' => $this->business->id, 'session_id' => $this->business->id, 'status' => 'connected', 'transport' => 'baileys',
        ]);
    }

    private function event(string $eventId, string $waId, string $phone = '923001239988'): array
    {
        return [
            'event_id' => $eventId,
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => $waId,
                'from_jid' => $phone.'@s.whatsapp.net',
                'from_phone' => '+'.$phone,
                'push_name' => 'Hamza',
                'message_type' => 'text',
                'content' => 'Menu please',
            ],
        ];
    }

    public function test_a_failed_event_is_processed_when_the_gateway_redelivers_it(): void
    {
        Queue::fake();
        $fail = true;
        Message::creating(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('simulated transient failure');
            }
        });

        $processor = app(GatewayEventProcessor::class);
        try {
            $processor->process($this->event('evt_retry_1', 'wamid_retry_1'));
            $this->fail('the first attempt should have thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated transient failure', $e->getMessage());
        }

        $this->assertSame('failed', WhatsAppGatewayEvent::where('event_id', 'evt_retry_1')->value('status'));
        $this->assertSame(0, Message::where('whatsapp_message_id', 'wamid_retry_1')->count());
        Queue::assertNothingPushed();

        $fail = false;
        $this->assertSame('processed', $processor->process($this->event('evt_retry_1', 'wamid_retry_1'))['status']);

        $this->assertSame(1, Message::where('whatsapp_message_id', 'wamid_retry_1')->count());
        $this->assertSame(1, WhatsAppGatewayEvent::where('event_id', 'evt_retry_1')->count(), 'the failed audit row is reused, not duplicated');
        $this->assertSame('processed', WhatsAppGatewayEvent::where('event_id', 'evt_retry_1')->value('status'));
        Queue::assertPushed(ProcessConversationMessage::class, 1);

        // A third delivery of an event that completed is still a duplicate.
        $this->assertSame('duplicate_ignored', $processor->process($this->event('evt_retry_1', 'wamid_retry_1'))['status']);
        $this->assertSame(1, Message::where('whatsapp_message_id', 'wamid_retry_1')->count());
        Queue::assertPushed(ProcessConversationMessage::class, 1);
    }

    public function test_an_event_being_processed_right_now_is_still_a_duplicate_but_an_abandoned_one_is_retried(): void
    {
        Queue::fake();
        $audit = WhatsAppGatewayEvent::create([
            'business_id' => $this->business->id, 'event_id' => 'evt_proc_1', 'event_type' => 'message.received',
            'gateway_message_id' => 'evt_proc_1', 'payload' => [], 'status' => 'processing',
        ]);
        $processor = app(GatewayEventProcessor::class);

        $this->assertSame('duplicate_ignored', $processor->process($this->event('evt_proc_1', 'wamid_proc_1'))['status']);
        $this->assertSame(0, Message::where('whatsapp_message_id', 'wamid_proc_1')->count());

        DB::table('whatsapp_gateway_events')->where('id', $audit->id)->update(['updated_at' => now()->subMinutes(30)]);
        $this->assertSame('processed', $processor->process($this->event('evt_proc_1', 'wamid_proc_1'))['status']);
        $this->assertSame(1, Message::where('whatsapp_message_id', 'wamid_proc_1')->count());
    }

    public function test_two_first_messages_from_a_new_phone_race_to_one_customer_and_keep_both_messages(): void
    {
        Queue::fake();
        $phone = '923007654321';
        $raced = false;
        $businessId = $this->business->id;
        // The competing request commits its insert right after this request's lookup found nothing.
        DB::listen(function ($query) use (&$raced, $phone, $businessId) {
            if (! $raced && str_starts_with($query->sql, 'select * from "customers"') && in_array('+'.$phone, $query->bindings, true)) {
                $raced = true;
                DB::table('customers')->insert([
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'phone' => '+'.$phone,
                    'name' => 'Winner',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $processor = app(GatewayEventProcessor::class);
        $processor->process($this->event('evt_race_1', 'wamid_race_1', $phone));
        $processor->process($this->event('evt_race_2', 'wamid_race_2', $phone));

        $this->assertTrue($raced);
        $this->assertSame(1, Customer::where('business_id', $this->business->id)->where('phone', '+'.$phone)->count());
        $this->assertSame(2, Message::whereIn('whatsapp_message_id', ['wamid_race_1', 'wamid_race_2'])->count());
        $this->assertSame(
            1,
            Message::whereIn('whatsapp_message_id', ['wamid_race_1', 'wamid_race_2'])->distinct()->count('conversation_id'),
            'both messages land in the winner\'s single conversation'
        );
    }

    private function queuedBotJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%ProcessConversationMessage%')->count();
    }

    public function test_the_ai_job_is_only_dispatched_after_the_transaction_commits(): void
    {
        config(['queue.default' => 'database']);
        $processor = app(GatewayEventProcessor::class);

        DB::transaction(function () use ($processor) {
            $processor->process($this->event('evt_commit_1', 'wamid_commit_1'));
            $this->assertSame(0, $this->queuedBotJobs(), 'nothing is queued while the transaction is still open');
        });

        $this->assertSame(1, $this->queuedBotJobs());
    }

    public function test_a_rolled_back_transaction_never_dispatches_the_ai_job(): void
    {
        config(['queue.default' => 'database']);
        $processor = app(GatewayEventProcessor::class);

        try {
            DB::transaction(function () use ($processor) {
                $processor->process($this->event('evt_commit_2', 'wamid_commit_2'));
                throw new \RuntimeException('roll back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->queuedBotJobs());
        $this->assertSame(0, Message::where('whatsapp_message_id', 'wamid_commit_2')->count());
    }
}
