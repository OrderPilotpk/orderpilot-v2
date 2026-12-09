<?php

use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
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
config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.subscription.grace_hours' => 72]);

DB::table('plan_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 15;
while ((int) DB::table('plan_worker_barriers')->where('barrier', $barrier)->count() < (int) $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the lifecycle PostgreSQL barrier.');
    }
    usleep(5000);
}

try {
    $service = app(SubscriptionService::class);
    $writer = app(SubscriptionPeriodWriter::class);
    $actor = (string) Str::uuid();
    $result = match ($payload['action']) {
        'cancel' => ['lock_version' => $service->cancelAtPeriodEnd($payload['subscription_id'], 'race cancel', $actor)->lock_version],
        'cancel_now' => ['lock_version' => $service->cancelImmediately($payload['subscription_id'], 'race cancel now', $actor)->lock_version],
        'schedule' => ['lock_version' => $service->schedulePlanChange($payload['subscription_id'], $payload['version_id'], CarbonImmutable::now()->addDays(60), 'race schedule', $actor)->lock_version],
        'unschedule' => ['lock_version' => $service->cancelScheduledPlanChange($payload['subscription_id'], 'race unschedule', $actor)->lock_version],
        'renew' => ['period' => $writer->activateForPayment(SubscriptionPayment::query()->findOrFail($payload['payment_id']), CarbonImmutable::now())->id],
        'comp' => ['period' => $service->grantComplimentary($payload['subscription_id'], 1, 'race complimentary', $actor)->id],
        'reconcile' => ['exit' => Artisan::call('subscriptions:reconcile')],
        'raw_period' => (function () use ($payload) {
            DB::table('subscription_periods')->insert([
                'id' => (string) Str::uuid(), 'business_id' => $payload['business_id'], 'subscription_id' => $payload['subscription_id'], 'plan_version_id' => $payload['version_id'],
                'starts_at' => $payload['starts_at'], 'ends_at' => $payload['ends_at'], 'source' => 'complimentary', 'reason' => 'raw race', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['inserted' => true];
        })(),
        default => throw new InvalidArgumentException('Unknown action'),
    };
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (SubscriptionException $e) {
    echo json_encode(['ok' => true, 'refused' => $e->errorCode]);          // a business refusal is a valid outcome of a race
} catch (Illuminate\Database\QueryException $e) {
    echo json_encode(['ok' => true, 'db_refused' => (string) $e->getCode(), 'message' => substr($e->getMessage(), 0, 200)]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
    exit(1);
}
