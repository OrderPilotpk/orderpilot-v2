<?php

namespace Tests\PostgresConcurrency;

use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostgresInboundIdempotencyConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');

        if (! Schema::hasTable('inbound_idempotency_worker_barriers')) {
            Schema::create('inbound_idempotency_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    public function test_concurrent_inbound_messages_with_same_wamid_under_parallel_workers(): void
    {
        $business = Business::create([
            'name' => 'Concurrency Inbound Cafe',
            'slug' => 'concurrency-inbound-cafe-'.Str::random(6),
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $wamid = 'wamid_race_'.(string) Str::uuid();
        $senderDigits = '92300'.random_int(1000000, 9999999);
        $senderPhone = "+{$senderDigits}";
        $remoteJid = "{$senderDigits}@s.whatsapp.net";

        $payload1 = [
            'event' => [
                'event_id' => 'evt_parallel_1_'.(string) Str::uuid(),
                'event_type' => 'message.received',
                'session_id' => $business->id,
                'payload' => [
                    'whatsapp_message_id' => $wamid,
                    'from_phone' => $senderPhone,
                    'remote_jid' => $remoteJid,
                    'canonical_reply_jid' => $remoteJid,
                    'push_name' => 'Parallel Sender',
                    'message_type' => 'text',
                    'content' => '1 Zinger Burger add kardo',
                    'direction' => 'inbound',
                ],
            ],
        ];

        $payload2 = [
            'event' => [
                'event_id' => 'evt_parallel_2_'.(string) Str::uuid(),
                'event_type' => 'message.received',
                'session_id' => $business->id,
                'payload' => [
                    'whatsapp_message_id' => $wamid,
                    'from_phone' => $senderPhone,
                    'remote_jid' => $remoteJid,
                    'canonical_reply_jid' => $remoteJid,
                    'push_name' => 'Parallel Sender',
                    'message_type' => 'text',
                    'content' => '1 Zinger Burger add kardo',
                    'direction' => 'inbound',
                ],
            ],
        ];

        $results = $this->runWorkers([$payload1, $payload2]);

        $this->assertCount(2, $results);
        $this->assertTrue($results[0]['ok'], 'Worker 1 error: '.($results[0]['error'] ?? ''));
        $this->assertTrue($results[1]['ok'], 'Worker 2 error: '.($results[1]['error'] ?? ''));
        fwrite(STDERR, "\nWORKER RESULTS: " . json_encode($results) . "\n");

        // Query the authoritative PostgreSQL messages table
        $messageCount = Message::query()
            ->where('business_id', $business->id)
            ->where('whatsapp_message_id', $wamid)
            ->count();

        $conversation = Conversation::query()
            ->where('business_id', $business->id)
            ->first();

        // Under the current unfixed code, this assertion will reveal the duplicate insertion!
        // We record the exact state.
        $this->assertSame(
            1,
            $messageCount,
            "INBOUND IDEMPOTENCY RACE DETECTED: Expected exactly 1 message, but found {$messageCount} duplicate rows in PostgreSQL."
        );

        $this->assertNotNull($conversation);
        $this->assertSame(
            2,
            (int) $conversation->next_inbound_sequence,
            "SEQUENCE INVARIANT VIOLATED: Expected next_inbound_sequence to be 2 (one sequence assigned), but got {$conversation->next_inbound_sequence}."
        );
    }

    private function runWorkers(array $payloads): array
    {
        $count = count($payloads);
        $barrier = 'inbound-barrier-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        $pipesByProcess = [];

        foreach ($payloads as $payload) {
            $command = [
                PHP_BINARY,
                __DIR__.'/inbound_idempotency_worker.php',
                base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)),
                $barrier,
                (string) $count,
            ];

            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = $process;
            $pipesByProcess[] = $pipes;
        }

        $results = [];
        foreach ($processes as $index => $process) {
            $stdout = stream_get_contents($pipesByProcess[$index][1]);
            $stderr = stream_get_contents($pipesByProcess[$index][2]);
            fclose($pipesByProcess[$index][1]);
            fclose($pipesByProcess[$index][2]);
            $exitCode = proc_close($process);

            $decoded = json_decode($stdout, true);
            if ($exitCode === 0 && is_array($decoded)) {
                $results[] = $decoded;
            } else {
                $results[] = [
                    'ok' => false,
                    'error' => $stderr ?: $stdout ?: "Process exited with code {$exitCode}",
                    'stdout' => $stdout,
                    'stderr' => $stderr,
                ];
            }
        }

        return $results;
    }
}
