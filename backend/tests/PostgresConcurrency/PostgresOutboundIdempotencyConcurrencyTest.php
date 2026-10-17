<?php

namespace Tests\PostgresConcurrency;

use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppOutboundClaim;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PostgresOutboundIdempotencyConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');

        if (! Schema::hasTable('outbound_idempotency_worker_barriers')) {
            Schema::create('outbound_idempotency_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }

        if (! Schema::hasTable('outbound_gateway_dispatches')) {
            Schema::create('outbound_gateway_dispatches', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('business_id');
                $table->string('client_message_id')->nullable();
                $table->string('to_target');
                $table->text('content');
                $table->timestamp('created_at');
            });
        }
    }

    public function test_concurrent_outbound_messages_with_same_client_message_id_under_parallel_workers(): void
    {
        $business = Business::create([
            'name' => 'Concurrency Outbound Cafe',
            'slug' => 'concurrency-outbound-cafe-'.Str::random(6),
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => "business_{$business->id}",
            'status' => 'connected',
            'phone_number' => '+923001234567',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Concurrent Customer',
            'phone' => '+923005554433',
            'whatsapp_jid' => '923005554433@s.whatsapp.net',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'ai',
            'channel' => 'whatsapp',
            'remote_jid' => '923005554433@s.whatsapp.net',
        ]);

        $clientMessageId = 'client_race_'.(string) Str::uuid();

        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => $clientMessageId,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Your order is confirmed via concurrent worker!',
            'status' => 'queued',
        ]);

        $payload1 = [
            'business_id' => $business->id,
            'to_phone' => $customer->whatsapp_jid,
            'content' => $message->content,
            'options' => [
                'client_message_id' => $clientMessageId,
            ],
        ];

        $payload2 = [
            'business_id' => $business->id,
            'to_phone' => $customer->whatsapp_jid,
            'content' => $message->content,
            'options' => [
                'client_message_id' => $clientMessageId,
            ],
        ];

        $results = $this->runWorkers([$payload1, $payload2]);

        $this->assertCount(2, $results);
        $this->assertTrue($results[0]['ok'], 'Worker 1 error: '.($results[0]['error'] ?? ''));
        $this->assertTrue($results[1]['ok'], 'Worker 2 error: '.($results[1]['error'] ?? ''));

        // 1. Verify exactly 1 database claim was inserted in PostgreSQL
        $claims = WhatsAppOutboundClaim::where('business_id', $business->id)
            ->where('client_message_id', $clientMessageId)
            ->get();

        $this->assertCount(1, $claims, 'Expected exactly 1 claim record in PostgreSQL, but found duplicate claims.');
        $this->assertSame('sent', $claims->first()->status);

        // 2. Verify external gateway was dispatched EXACTLY once across both parallel workers
        $dispatches = DB::table('outbound_gateway_dispatches')
            ->where('business_id', $business->id)
            ->where('client_message_id', $clientMessageId)
            ->get();

        $this->assertCount(1, $dispatches, 'OUTBOUND RACE DETECTED: Expected exactly 1 gateway dispatch, but found multiple.');

        // 3. Verify Message model reached sent state with the provider message ID
        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertNotNull($message->whatsapp_message_id);
        $this->assertSame($claims->first()->provider_message_id, $message->whatsapp_message_id);
    }

    private function runWorkers(array $payloads): array
    {
        $barrier = 'barrier_outbound_'.(string) Str::uuid();
        $expectedCount = count($payloads);
        $workerScript = base_path('tests/PostgresConcurrency/outbound_idempotency_worker.php');

        $processes = [];
        foreach ($payloads as $payload) {
            $encoded = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));
            $process = new Process([
                PHP_BINARY,
                $workerScript,
                $encoded,
                $barrier,
                (string) $expectedCount,
            ], base_path());
            $process->start();
            $processes[] = $process;
        }

        $outputs = [];
        foreach ($processes as $process) {
            $process->wait();
            $stdout = trim($process->getOutput());
            $stderr = trim($process->getErrorOutput());

            if (! $process->isSuccessful()) {
                $decoded = json_decode($stdout, true);
                if (is_array($decoded)) {
                    $outputs[] = $decoded;
                } else {
                    $outputs[] = [
                        'ok' => false,
                        'error' => "Process failed (exit {$process->getExitCode()}): {$stderr} | {$stdout}",
                    ];
                }
                continue;
            }

            $decoded = json_decode($stdout, true);
            if (! is_array($decoded)) {
                $outputs[] = [
                    'ok' => false,
                    'error' => "Invalid worker stdout: {$stdout} | stderr: {$stderr}",
                ];
                continue;
            }

            $outputs[] = $decoded;
        }

        return $outputs;
    }
}
