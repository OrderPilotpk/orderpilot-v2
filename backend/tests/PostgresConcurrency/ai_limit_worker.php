<?php

use App\Domain\Agent\Integration\AiDailyRunQuota;
use App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource;
use App\Models\Business;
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

DB::table('wallet_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 10;
while ((int) DB::table('wallet_worker_barriers')->where('barrier', $barrier)->count() < $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the AI limit PostgreSQL barrier.');
    }
    usleep(10000);
}

try {
    // TEST-ONLY plan source for this worker process: the restaurant's plan carries ai_daily_runs = the payload limit.
    $limit = (int) $payload['limit'];
    $app->instance(PlanEntitlementSource::class, new class($limit) implements PlanEntitlementSource
    {
        public function __construct(private int $limit) {}

        public function featuresFor(Business $business): ?array
        {
            return [];
        }

        public function limitsFor(Business $business): array
        {
            return ['ai_daily_runs' => $this->limit];
        }
    });

    $business = Business::query()->findOrFail($payload['business_id']);
    $taken = [];
    for ($i = 0; $i < (int) ($payload['attempts'] ?? 1); $i++) {
        $taken[] = app(AiDailyRunQuota::class)->reserve($business);
    }
    echo json_encode(['ok' => true, 'result' => ['taken' => count(array_filter($taken))]], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'error' => $exception->getMessage(), 'class' => $exception::class], JSON_THROW_ON_ERROR);
    exit(1);
}
