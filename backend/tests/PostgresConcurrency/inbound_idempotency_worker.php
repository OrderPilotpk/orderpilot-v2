<?php

use App\Services\GatewayEventProcessor;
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

DB::table('inbound_idempotency_worker_barriers')->insert([
    'barrier' => $barrier,
    'worker_id' => (string) Str::uuid(),
    'created_at' => now(),
]);

$deadline = microtime(true) + 10;
while ((int) DB::table('inbound_idempotency_worker_barriers')->where('barrier', $barrier)->count() < $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for inbound idempotency PostgreSQL barrier.');
    }
    usleep(10000);
}

try {
    $result = app(GatewayEventProcessor::class)->process($payload['event']);
    echo json_encode([
        'ok' => true,
        'result' => $result,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode([
        'ok' => false,
        'error' => $exception->getMessage(),
        'class' => $exception::class,
    ], JSON_THROW_ON_ERROR);
    exit(1);
}
