<?php

use App\Domain\Business\Services\BusinessApprovalException;
use App\Domain\CommercialBilling\Onboarding\MonthlyBusinessApprovalService;
use App\Domain\CommercialBilling\Onboarding\MonthlyEnrollment;
use App\Domain\CommercialBilling\Onboarding\OnboardingException;
use App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService;
use App\Domain\CommercialBilling\Plans\SubscriptionPlanService;
use App\Http\Controllers\Api\V1\SuperAdminController;
use App\Models\User;
use Illuminate\Http\Request;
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
        // The real approve endpoint (fresh-consent gate and approval in one transaction under the business row lock), as the SuperAdmin calls it.
        'approve_http' => (function () use ($payload) {
            $request = Request::create('/', 'POST', $payload['body'] ?? []);
            $admin = User::query()->findOrFail($payload['admin_id']);
            $request->setUserResolver(fn () => $admin);
            $response = app(SuperAdminController::class)->approveBusiness($request, $payload['business_id']);

            return ['status' => $response->getStatusCode(), 'code' => $response->getData(true)['error']['code'] ?? null];
        })(),
        'propose' => (function () use ($payload) {
            $svc = app(SignupTermsReconsentService::class);
            $svc->propose($payload['business_id'], $svc->termsFor('monthly_subscription', $payload['version_id']), 'worker proposal', true, $payload['admin_id']);

            return ['proposed' => $payload['version_id']];
        })(),
        'accept' => (function () use ($payload) {
            $done = app(SignupTermsReconsentService::class)->accept($payload['business_id'], $payload['fingerprint'], $payload['user_id'], '203.0.113.5');

            return ['already_accepted' => $done['already_accepted']];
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
