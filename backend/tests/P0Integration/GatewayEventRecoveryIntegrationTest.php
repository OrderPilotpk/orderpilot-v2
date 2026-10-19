<?php

namespace Tests\P0Integration;

use App\Models\Business;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppGatewayEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use App\Services\GatewayEventProcessor;
use App\Jobs\SendWhatsAppMessage;
use App\Jobs\ProcessConversationMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Cart;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Domain\AI\Tools\AddToCartTool;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class GatewayEventRecoveryIntegrationTest extends TestCase
{
    public function test_real_postgres_cart_action_receipts_allow_siblings_and_replay_without_duplicate_rows(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('redis', config('queue.default'));

        $suffix = bin2hex(random_bytes(6));
        $business = Business::create(['name' => "P0 cart {$suffix}", 'slug' => "p0-cart-{$suffix}", 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => false]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cart Tester', 'phone' => "+92300{$suffix}"]);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai', 'metadata' => []]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'P0 Cart']);
        $firstItem = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'P0 Biryani', 'price' => 380, 'is_available' => true]);
        $secondItem = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'P0 Pizza', 'price' => 1250, 'is_available' => true]);
        $inbound = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'one biryani and pizza', 'status' => 'received', 'message_type' => 'text']);

        $queue = "p0-cart-actions-{$suffix}";
        Redis::connection()->del("queues:{$queue}");
        try {
            config(['queue.connections.redis.queue' => $queue]);
            ProcessConversationMessage::dispatch($conversation->id, $inbound->id)->onQueue($queue);
            $this->assertSame(1, Queue::size($queue));

            $tool = app(AddToCartTool::class);
            $context = ['business_id' => (string) $business->id, 'conversation_id' => (string) $conversation->id, 'incoming_message_id' => (string) $inbound->id, 'trusted_programmatic_context' => true];
            $first = $tool->execute(['item_id' => (string) $firstItem->id, 'quantity' => 1], $context);
            $second = $tool->execute(['item_id' => (string) $secondItem->id, 'quantity' => 2], $context);
            $retry = $tool->execute(['item_id' => (string) $firstItem->id, 'quantity' => 1], $context);

            $this->assertSame('applied', $first['action_receipt']['result']);
            $this->assertSame('applied', $second['action_receipt']['result']);
            $this->assertSame('replayed', $retry['action_receipt']['result']);
            $cart = Cart::where('conversation_id', $conversation->id)->where('status', 'active')->with('items')->firstOrFail();
            $this->assertCount(2, $cart->items);
            $this->assertSame(3, $cart->items->sum('quantity'));
            $this->assertSame(2880.0, (float) $cart->subtotal);
            $this->assertSame(2880.0, (float) $cart->total);
            $this->assertCount(2, $conversation->fresh()->metadata['committed_cart_actions'] ?? []);
        } finally {
            Redis::connection()->del("queues:{$queue}", "queues:{$queue}:reserved", "queues:{$queue}:delayed");
        }
    }

    public function test_two_real_postgres_workers_claim_one_gateway_event_and_create_one_message(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('redis', config('queue.default'));

        $suffix = bin2hex(random_bytes(6));
        $business = Business::create(['name' => "P0 {$suffix}", 'slug' => "p0-{$suffix}", 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => false]);
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => $business->id, 'status' => 'connected', 'transport' => 'baileys']);
        $event = [
            'event_id' => "evt-p0-race-{$suffix}", 'event_type' => 'message.received', 'session_id' => $business->id,
            'payload' => ['whatsapp_message_id' => "wamid-p0-race-{$suffix}", 'from_phone' => '+923001234567', 'content' => 'exactly once'],
        ];
        $command = [PHP_BINARY, __DIR__.'/gateway_event_worker.php', base64_encode(json_encode($event, JSON_THROW_ON_ERROR))];
        $processes = [];
        foreach (range(1, 2) as $_) {
            $processes[] = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $streams[] = $pipes;
        }
        foreach ($processes as $index => $process) {
            fclose($streams[$index][0]);
            $stdout = stream_get_contents($streams[$index][1]); fclose($streams[$index][1]);
            $stderr = stream_get_contents($streams[$index][2]); fclose($streams[$index][2]);
            $this->assertSame(0, proc_close($process), $stderr);
            $results[] = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        }
        $this->assertSame(1, Message::where('whatsapp_message_id', $event['payload']['whatsapp_message_id'])->count());
        $this->assertSame(1, WhatsAppGatewayEvent::where('event_id', $event['event_id'])->count());
        $this->assertSame('processed', WhatsAppGatewayEvent::where('event_id', $event['event_id'])->value('status'));
    }

    public function test_two_real_workers_reclaim_an_expired_lease_without_duplicate_side_effects(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $business = Business::create(['name' => "P0 lease {$suffix}", 'slug' => "p0-lease-{$suffix}", 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => false]);
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => $business->id, 'status' => 'connected', 'transport' => 'baileys']);
        $eventId = "evt-p0-lease-{$suffix}";
        WhatsAppGatewayEvent::create(['business_id' => $business->id, 'event_id' => $eventId, 'gateway_message_id' => $eventId, 'event_type' => 'message.received', 'payload' => [], 'status' => 'processing', 'attempts' => 1, 'claim_token' => (string) \Illuminate\Support\Str::uuid(), 'lease_until' => now()->subSecond()]);
        $event = ['event_id' => $eventId, 'event_type' => 'message.received', 'session_id' => $business->id, 'payload' => ['whatsapp_message_id' => "wamid-p0-lease-{$suffix}", 'from_phone' => '+923001234567', 'content' => 'lease recovery']];
        $command = [PHP_BINARY, __DIR__.'/gateway_event_worker.php', base64_encode(json_encode($event, JSON_THROW_ON_ERROR))];
        foreach (range(1, 2) as $_) { $processes[] = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path()); $streams[] = $pipes; }
        foreach ($processes as $i => $process) { fclose($streams[$i][0]); $out = stream_get_contents($streams[$i][1]); fclose($streams[$i][1]); $err = stream_get_contents($streams[$i][2]); fclose($streams[$i][2]); $this->assertSame(0, proc_close($process), $err); $results[] = json_decode($out, true, 512, JSON_THROW_ON_ERROR); }
        $audit = WhatsAppGatewayEvent::where('event_id', $eventId)->firstOrFail();
        $this->assertSame('processed', $audit->status);
        $this->assertSame(2, $audit->attempts);
        $this->assertSame(1, Message::where('whatsapp_message_id', $event['payload']['whatsapp_message_id'])->count());
    }

    public function test_real_postgres_workers_assign_unique_conversation_turn_sequences(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $business = Business::create(['name' => "P0 sequence {$suffix}", 'slug' => "p0-sequence-{$suffix}", 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => false]);
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => $business->id, 'status' => 'connected', 'transport' => 'baileys']);
        $events = [];
        foreach ([1, 2] as $i) $events[] = ['event_id' => "evt-p0-seq-{$suffix}-{$i}", 'event_type' => 'message.received', 'session_id' => $business->id, 'payload' => ['whatsapp_message_id' => "wamid-p0-seq-{$suffix}-{$i}", 'from_phone' => '+923001234567', 'content' => "turn {$i}"]];
        foreach ($events as $event) { $processes[] = proc_open([PHP_BINARY, __DIR__.'/gateway_event_worker.php', base64_encode(json_encode($event, JSON_THROW_ON_ERROR))], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path()); $streams[] = $pipes; }
        foreach ($processes as $i => $process) { fclose($streams[$i][0]); $out = stream_get_contents($streams[$i][1]); fclose($streams[$i][1]); $err = stream_get_contents($streams[$i][2]); fclose($streams[$i][2]); $this->assertSame(0, proc_close($process), $out.$err); }
        $sequences = Message::where('business_id', $business->id)->where('direction', 'inbound')->orderBy('turn_sequence')->pluck('turn_sequence')->all();
        $this->assertSame([1, 2], array_map('intval', $sequences));
        $this->assertSame(3, (int) Conversation::where('business_id', $business->id)->value('next_inbound_sequence'));
    }

    public function test_after_commit_dispatches_a_real_redis_job_that_reads_the_committed_inbound_message(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $queue = "p0-after-commit-{$suffix}";
        config(['queue.connections.redis.queue' => $queue]);
        $business = Business::create(['name' => "P0 queue {$suffix}", 'slug' => "p0-queue-{$suffix}", 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => true, 'metadata' => ['ai_enabled' => true, 'features' => ['baileys_gateway' => true, 'ai_bot' => true]]]);
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => $business->id, 'status' => 'connected', 'transport' => 'baileys']);
        $event = ['event_id' => "evt-p0-queue-{$suffix}", 'event_type' => 'message.received', 'session_id' => $business->id, 'payload' => ['whatsapp_message_id' => "wamid-p0-queue-{$suffix}", 'from_phone' => '+923001234567', 'content' => 'after commit']];
        $this->assertSame('processed', app(GatewayEventProcessor::class)->process($event)['status']);
        $this->assertSame(1, Message::where('whatsapp_message_id', $event['payload']['whatsapp_message_id'])->count());
        $this->assertGreaterThan(0, Queue::size($queue));
        $command = [PHP_BINARY, 'artisan', 'queue:work', 'redis', '--once', "--queue={$queue}", '--env=p0.docker.testing', '--tries=1', '--no-interaction'];
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
        fclose($pipes[0]); $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stdout.$stderr);
        $this->assertSame(1, Message::where('whatsapp_message_id', $event['payload']['whatsapp_message_id'])->count());
        $this->assertTrue(Message::where('business_id', $business->id)->where('direction', 'outbound')->exists());
    }

    public function test_real_redis_workers_process_conversation_turns_in_sequence_and_ignore_completed_retries(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $queue = "p0-fifo-{$suffix}";
        $business = Business::create(['name' => "P0 FIFO {$suffix}", 'slug' => "p0-fifo-{$suffix}", 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => false]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'FIFO Customer', 'phone' => '+923001234567']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'status' => 'open', 'handling_mode' => 'ai', 'next_inbound_sequence' => 3]);
        $first = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'whatsapp_message_id' => "wamid-p0-fifo-{$suffix}-1", 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'first', 'status' => 'received', 'turn_sequence' => 1]);
        $second = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'whatsapp_message_id' => "wamid-p0-fifo-{$suffix}-2", 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'second', 'status' => 'received', 'turn_sequence' => 2]);

        try {
            // A later turn must defer when no earlier sequence has completed.
            ProcessConversationMessage::dispatch($conversation->id, $second->id)->onQueue($queue);
            $this->runQueueWorker($queue);
            $conversation->refresh();
            $this->assertSame(0, (int) $conversation->last_processed_inbound_sequence);
            $this->assertSame(0, Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->where('metadata->source_message_id', (string) $second->id)->count());

            ProcessConversationMessage::dispatch($conversation->id, $first->id)->onQueue($queue);
            $this->runQueueWorker($queue);

            $conversation->refresh();
            $this->assertSame(1, (int) $conversation->last_processed_inbound_sequence);
            $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->where('metadata->source_message_id', (string) $first->id)->count());
            $this->assertSame(0, Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->where('metadata->source_message_id', (string) $second->id)->count());

            usleep(5500000);
            $this->runQueueWorker($queue);
            $conversation->refresh();
            $this->assertSame(2, (int) $conversation->last_processed_inbound_sequence);
            $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->where('metadata->source_message_id', (string) $second->id)->count());

            // A queue retry after the completed cursor advances must not repeat
            // a reply or any deterministic side effect for turn one.
            ProcessConversationMessage::dispatch($conversation->id, $first->id)->onQueue($queue);
            ProcessConversationMessage::dispatch($conversation->id, $first->id)->onQueue($queue);
            $this->runConcurrentQueueWorkers($queue, 2);
            $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->where('metadata->source_message_id', (string) $first->id)->count());
            $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->where('metadata->source_message_id', (string) $second->id)->count());
        } finally {
            Redis::connection()->command('del', ["queues:{$queue}", "queues:{$queue}:delayed", "queues:{$queue}:reserved", "queues:{$queue}:notify"]);
        }
    }

    public function test_real_redis_retry_reuses_one_outbound_message_identity_after_transient_gateway_failure(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $business = Business::create(['name' => "P0 retry {$suffix}", 'slug' => "p0-retry-{$suffix}", 'type' => 'restaurant', 'is_active' => true, 'metadata' => ['features' => ['baileys_gateway' => true]]]);
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => $business->id, 'status' => 'connected', 'transport' => 'baileys']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Queue Customer', 'phone' => '+923001234567', 'whatsapp_jid' => '923001234567@s.whatsapp.net']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'status' => 'open', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'client_message_id' => "client-p0-retry-{$suffix}", 'direction' => 'outbound', 'sender_type' => 'ai', 'content' => 'retry transport', 'status' => 'queued']);
        $queue = "p0-retry-{$suffix}";
        $state = sys_get_temp_dir().DIRECTORY_SEPARATOR.'orderpilot-p0-gateway-attempts'; @unlink($state);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:58081', __DIR__.'/gateway_stub.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
        try {
            SendWhatsAppMessage::dispatch($business->id, $customer->whatsapp_jid, $message->content, ['client_message_id' => $message->client_message_id, 'to_jid' => $customer->whatsapp_jid])->onQueue($queue);
            $this->runQueueWorker($queue);
            $this->assertSame('queued', $message->fresh()->status);
            usleep(2500000);
            $this->runQueueWorker($queue);
            $message->refresh();
            $this->assertSame('sent', $message->status);
            $this->assertSame('wamid-p0-retry-success', $message->whatsapp_message_id);
            $this->assertSame(1, Message::where('client_message_id', $message->client_message_id)->count());
            $this->assertSame('2', trim(file_get_contents($state)));
        } finally {
            proc_terminate($server); foreach ($pipes as $pipe) { if (is_resource($pipe)) fclose($pipe); }
        }
    }

    private function runQueueWorker(string $queue = 'default'): void
    {
        $process = proc_open([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--once', "--queue={$queue}", '--env=p0.docker.testing', '--tries=2', '--no-interaction'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
        fclose($pipes[0]); $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stdout.$stderr);
    }

    private function runConcurrentQueueWorkers(string $queue, int $workers): void
    {
        foreach (range(1, $workers) as $_) {
            $processes[] = proc_open([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--once', "--queue={$queue}", '--env=p0.docker.testing', '--tries=2', '--sleep=0', '--no-interaction'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $streams[] = $pipes;
        }

        foreach ($processes as $index => $process) {
            fclose($streams[$index][0]);
            $stdout = stream_get_contents($streams[$index][1]); fclose($streams[$index][1]);
            $stderr = stream_get_contents($streams[$index][2]); fclose($streams[$index][2]);
            $this->assertSame(0, proc_close($process), $stdout.$stderr);
        }
    }
}
