<?php

use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Accounting\AiSpendReservationSettlementService;
use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Statements\BillingStatementNumberGenerator;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Domain\AI\Statements\BusinessAiStatementCollectionService;
use App\Models\AiProviderCall;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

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

DB::table('task_115b_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 5;
while ((int) DB::table('task_115b_worker_barriers')->where('barrier', $barrier)->count() < $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for PostgreSQL concurrency barrier.');
    }
    usleep(10000);
}

try {
    $result = match ($payload['action']) {
        'authorize' => (function () use ($payload) {
            $result = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($payload['business_id']), $payload['model']);

            return ['authorized' => $result->authorized, 'reservation_id' => $result->reservationId, 'reason' => $result->reason, 'reserved' => $result->reservedAmount];
        })(),
        'settle' => (function () use ($payload) {
            app(AiSpendReservationSettlementService::class)->settleForProviderCall(AiProviderCall::query()->findOrFail($payload['call_id']));

            return ['ok' => true];
        })(),
        'release' => ['released' => app(BusinessAiBillingAccountService::class)->releaseExpired($payload['business_id'])],
        'number' => DB::transaction(fn () => ['number' => app(BillingStatementNumberGenerator::class)->next($payload['period_key'])]),
        'draft' => ['statement_id' => app(BusinessAiBillingStatementService::class)->generateDraft($payload['business_id'], Carbon\Carbon::parse($payload['start']), Carbon\Carbon::parse($payload['end']))->id],
        'finalize' => ['statement_id' => app(BusinessAiBillingStatementService::class)->finalize($payload['statement_id'])->id],
        'collect' => ['statement_id' => app(BusinessAiStatementCollectionService::class)->recordCollection($payload['statement_id'], (int) $payload['amount'], $payload['payment_method'] ?? 'cash', $payload['reference'] ?? 'REF-WORKER-'.(string) Str::uuid())->id],
        'budget' => (function () use ($payload) {
            $business = \App\Models\Business::query()->findOrFail($payload['business_id']);
            $entry = app(\App\Domain\AI\Api\AiBillingApiService::class)->addBudget(
                $business,
                $payload['amount'],
                $payload['entry_type'] ?? 'top_up',
                $payload['notes'] ?? null,
                $payload['reference'],
                'super_admin',
                $payload['user_id'] ?? null
            );
            return ['id' => $entry->id, 'amount_minor' => $entry->amount_minor];
        })(),
        'reverse' => ['statement_id' => app(BusinessAiStatementCollectionService::class)->reverseCollection($payload['collection_id'], 'concurrent validation')->id],
        'void' => ['statement_id' => app(BusinessAiStatementCollectionService::class)->voidStatement($payload['statement_id'], 'concurrent validation')->id],
        'waive' => ['statement_id' => app(BusinessAiStatementCollectionService::class)->waiveOutstanding($payload['statement_id'], 'concurrent validation')->id],
        'order_verify_payment' => (function () use ($payload) {
            return DB::transaction(function () use ($payload) {
                $order = \App\Models\RestaurantOrder::whereKey($payload['order_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                app(\App\Domain\Restaurant\Services\RestaurantOrderStateMachine::class)
                    ->assertPaymentVerificationAllowed($order);

                $order->update([
                    'payment_status' => 'verified',
                    'payment_verified_at' => now(),
                    'payment_rejection_reason' => null,
                ]);

                return ['order_id' => $order->id, 'payment_status' => $order->payment_status];
            });
        })(),
        'order_reject_payment' => (function () use ($payload) {
            return DB::transaction(function () use ($payload) {
                $order = \App\Models\RestaurantOrder::whereKey($payload['order_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                app(\App\Domain\Restaurant\Services\RestaurantOrderStateMachine::class)
                    ->assertPaymentRejectionAllowed($order);

                $order->update([
                    'payment_status' => 'rejected',
                    'payment_rejected_at' => now(),
                    'payment_rejection_reason' => $payload['reason'] ?? 'Invalid receipt',
                ]);

                return ['order_id' => $order->id, 'payment_status' => $order->payment_status];
            });
        })(),
        'order_update_status' => (function () use ($payload) {
            return DB::transaction(function () use ($payload) {
                $order = \App\Models\RestaurantOrder::whereKey($payload['order_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $target = $payload['status'];
                app(\App\Domain\Restaurant\Services\RestaurantOrderStateMachine::class)
                    ->assertCanAdvanceStatus($order, $target);

                if (!\App\Domain\Restaurant\Services\RestaurantOrderStateMachine::canTransition($order->status, $target)) {
                    throw new \InvalidArgumentException("INVALID_STATUS_TRANSITION: Cannot transition from {$order->status} to {$target}");
                }

                $updates = ['status' => $target];
                if ($target === 'completed' && !$order->completed_at) {
                    $updates['completed_at'] = now();
                }
                $order->update($updates);

                return ['order_id' => $order->id, 'status' => $order->status];
            });
        })(),
        default => throw new InvalidArgumentException('Unknown PostgreSQL worker action.'),
    };
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'error' => $exception->getMessage(), 'class' => $exception::class], JSON_THROW_ON_ERROR);
    exit(1);
}
