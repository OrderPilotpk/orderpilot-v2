<?php

use App\Domain\Business\Services\BusinessApprovalException;
use App\Domain\CommercialBilling\Onboarding\MonthlyBusinessApprovalService;
use App\Domain\CommercialBilling\Onboarding\MonthlyEnrollment;
use App\Domain\CommercialBilling\Onboarding\OnboardingException;
use App\Domain\CommercialBilling\Plans\SubscriptionPlanService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestMonthlyEnrollment;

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
config(['commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.monthly.onboarding_enabled' => true]);
$app->bind(MonthlyEnrollment::class, TestMonthlyEnrollment::class);

DB::table('plan_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 15;
while ((int) DB::table('plan_worker_barriers')->where('barrier', $barrier)->count() < (int) $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the onboarding PostgreSQL barrier.');
    }
    usleep(10000);
}

try {
    $result = match ($payload['action']) {
        'approve' => (function () use ($payload) {
            $done = app(MonthlyBusinessApprovalService::class)->approve($payload['business_id'], ['plan_version_id' => $payload['version_id'] ?? null, 'reason' => 'worker', 'reconsent_required' => false], $payload['admin_id']);

            return ['subscription_id' => $done['subscription']->id];
        })(),
        'archive' => ['archived' => app(SubscriptionPlanService::class)->archive($payload['plan_id'], 'worker archive', null)->status],
        default => throw new InvalidArgumentException('Unknown action'),
    };
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (BusinessApprovalException|OnboardingException $e) {
    echo json_encode(['ok' => true, 'refused' => $e instanceof OnboardingException ? $e->errorCode : $e->errorCode]);   // a business refusal is a valid outcome of a race
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
    exit(1);
}
