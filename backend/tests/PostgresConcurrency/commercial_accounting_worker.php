<?php

use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialStatementService;
use Carbon\Carbon;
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
DB::table('commercial_accounting_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 10;
while ((int) DB::table('commercial_accounting_worker_barriers')->where('barrier', $barrier)->count() < $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for commercial accounting PostgreSQL barrier.');
    }
    usleep(10000);
}

try {
    $result = match ($payload['action']) {
        'draft' => (function () use ($payload) {
            $statement = app(CommercialStatementService::class)->generateDraft($payload['business_id'], Carbon::parse($payload['start']), Carbon::parse($payload['end']));

            return ['statement_id' => $statement->id, 'statement_number' => $statement->statement_number];
        })(),
        'finalize' => (function () use ($payload) {
            $statement = app(CommercialStatementService::class)->finalize($payload['statement_id']);

            return ['statement_id' => $statement->id, 'status' => $statement->statement_status];
        })(),
        'collect' => (function () use ($payload) {
            $collection = app(CommercialCollectionService::class)->record($payload['business_id'], $payload['statement_id'], (int) $payload['amount_minor'], ['idempotency_key' => 'pg-collection-'.Str::uuid()]);

            return ['collection_id' => $collection->id, 'amount_minor' => $collection->amount_minor];
        })(),
        'add_adjustment' => (function () use ($payload) {
            $adjustment = app(CommercialAdjustmentService::class)->add($payload['business_id'], [
                'order_billing_entry_id' => $payload['order_billing_entry_id'] ?? null,
                'amount_minor' => (int) $payload['amount_minor'],
                'reason' => (string) ($payload['reason'] ?? 'Worker adjustment'),
                'idempotency_key' => $payload['idempotency_key'] ?? null,
            ]);

            return ['adjustment_id' => $adjustment->id, 'amount_minor' => $adjustment->amount_minor];
        })(),
        'verify_payment' => (function () use ($payload) {
            $payment = app(CommercialPaymentService::class)->verify(
                $payload['payment_id'],
                [['statement_id' => $payload['statement_id'], 'amount_minor' => (int) $payload['amount_minor']]],
                'pg-admin-'.$payload['payment_id'],
            );

            return ['payment_id' => $payment->id, 'status' => $payment->status];
        })(),
        default => throw new InvalidArgumentException('Unknown commercial accounting worker action.'),
    };
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'error' => $exception->getMessage(), 'class' => $exception::class], JSON_THROW_ON_ERROR);
    exit(1);
}
