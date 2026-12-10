<?php

use App\Domain\CommercialBilling\Plans\PlanException;
use App\Domain\CommercialBilling\Plans\SubscriptionPlanService;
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
config(['commercial_billing.monthly.plan_publication_enabled' => true]);

DB::table('plan_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 10;
while ((int) DB::table('plan_worker_barriers')->where('barrier', $barrier)->count() < (int) $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the plan PostgreSQL barrier.');
    }
    usleep(10000);
}

try {
    $service = app(SubscriptionPlanService::class);
    $result = match ($payload['action']) {
        'publish' => ['status' => $service->publish($payload['plan_id'], $payload['version_id'], 'worker publish', null)->status],
        'recommend' => ['recommended' => $service->updatePresentation($payload['plan_id'], ['is_recommended' => true], 'worker recommend', null)->is_recommended],
        default => throw new InvalidArgumentException('Unknown action'),
    };
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (PlanException $e) {
    echo json_encode(['ok' => true, 'refused' => $e->errorCode]);   // a business refusal is a valid outcome of a race
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
    exit(1);
}
