<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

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
config([
    'commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.subscription.upgrade_requests_enabled' => true,
    'security.superadmin.two_factor_required' => false, 'cache.default' => 'array',
]);

DB::table('plan_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 20;
while ((int) DB::table('plan_worker_barriers')->where('barrier', $barrier)->count() < (int) $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the upgrade-request PostgreSQL barrier.');
    }
    usleep(5000);
}

try {
    Sanctum::actingAs(User::query()->findOrFail($payload['user_id']), ['*']);
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    if (! empty($payload['business_id'])) {
        $server['HTTP_X_BUSINESS_ID'] = $payload['business_id'];
    }
    $request = Request::create('/api/v1/'.$payload['path'], $payload['method'], [], [], [], $server, json_encode($payload['body'] ?? new stdClass));
    $response = $app->make(HttpKernel::class)->handle($request);
    echo json_encode(['ok' => true, 'status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
    exit(1);
}
