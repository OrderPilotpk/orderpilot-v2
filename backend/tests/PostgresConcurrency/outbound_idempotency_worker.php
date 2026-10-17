<?php

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\SendWhatsAppMessage;
use App\Models\WhatsAppConnection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.pgsql.testing');
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== 'orderpilot_concurrency_test') {
    fwrite(STDERR, "Unsafe PostgreSQL concurrency worker configuration.\n");
    exit(2);
}

[$script, $encoded, $barrier, $expected] = array_pad($argv, 4, null);
$payload = json_decode(base64_decode((string) $encoded), true, 512, JSON_THROW_ON_ERROR);
$expected = (int) $expected;

DB::table('outbound_idempotency_worker_barriers')->insert([
    'barrier' => $barrier,
    'worker_id' => (string) Str::uuid(),
    'created_at' => now(),
]);

$deadline = microtime(true) + 10;
while ((int) DB::table('outbound_idempotency_worker_barriers')->where('barrier', $barrier)->count() < $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for outbound idempotency PostgreSQL barrier.');
    }
    usleep(10000);
}

class TrackingPostgresWhatsAppGateway implements WhatsAppGateway
{
    public function connect(WhatsAppConnection $connection): array
    {
        return ['status' => 'connected'];
    }

    public function disconnect(WhatsAppConnection $connection): bool
    {
        return true;
    }

    public function reconnect(WhatsAppConnection $connection): array
    {
        return ['status' => 'connected'];
    }

    public function getConnectionStatus(WhatsAppConnection $connection): string
    {
        return 'connected';
    }

    public function sendMessage(WhatsAppConnection $connection, string $to, string $content, array $options = []): array
    {
        $dispatchId = (string) Str::uuid();
        $clientMessageId = $options['client_message_id'] ?? null;

        DB::table('outbound_gateway_dispatches')->insert([
            'id' => $dispatchId,
            'business_id' => $connection->business_id,
            'client_message_id' => $clientMessageId,
            'to_target' => $to,
            'content' => $content,
            'created_at' => now(),
        ]);

        return [
            'success' => true,
            'message_id' => 'WAMID_PG_' . Str::random(12),
        ];
    }
}

try {
    if (isset($payload['action']) && $payload['action'] === 'gateway_event') {
        $processor = app(\App\Services\GatewayEventProcessor::class);
        $result = $processor->process($payload['event']);

        echo json_encode([
            'ok' => true,
            'result' => $result,
        ], JSON_THROW_ON_ERROR);
    } else {
        $job = new SendWhatsAppMessage(
            $payload['business_id'],
            $payload['to_phone'],
            $payload['content'],
            $payload['options']
        );

        $job->handle(new TrackingPostgresWhatsAppGateway);

        echo json_encode([
            'ok' => true,
            'business_id' => $payload['business_id'],
            'client_message_id' => $payload['options']['client_message_id'] ?? null,
        ], JSON_THROW_ON_ERROR);
    }
} catch (Throwable $exception) {
    echo json_encode([
        'ok' => false,
        'error' => $exception->getMessage(),
        'class' => $exception::class,
    ], JSON_THROW_ON_ERROR);
    exit(1);
}
