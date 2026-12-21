<?php

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentRefusal;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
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
config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);

$proofPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pgpay-'.Str::uuid().'.png';
// A job may ask for a fixed screenshot (`proof_salt`) so several workers upload the very same file (QA-BILL-1 race); otherwise each file is unique.
file_put_contents($proofPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true).($payload['proof_salt'] ?? Str::random(8)));
$proof = new UploadedFile($proofPath, 'proof.png', 'image/png', null, true);

DB::table('payment_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 10;
while ((int) DB::table('payment_worker_barriers')->where('barrier', $barrier)->count() < (int) $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the payment PostgreSQL barrier.');
    }
    usleep(10000);
}

try {
    $result = match ($payload['action']) {
        'submit' => (function () use ($payload, $proof) {
            [$payment, $replayed] = app(SubscriptionPaymentService::class)->submit($payload['business_id'], $payload['invoice_id'], $payload['in'], $proof, $payload['actor_id']);

            return ['payment_id' => $payment->id, 'replayed' => $replayed];
        })(),
        'verify' => ['status' => app(SubscriptionPaymentService::class)->verify($payload['payment_id'], $payload['actor_id'], (int) $payload['amount'])->status],
        'reverse' => ['status' => app(SubscriptionPaymentService::class)->reverse($payload['payment_id'], 'race reversal', $payload['actor_id'])->status],
        'topup' => (function () use ($payload, $proof) {
            $business = Business::query()->findOrFail($payload['business_id']);
            $topUp = app(WalletTopUpService::class)->submit($business, ['amount_minor' => 50000, 'payment_method' => 'bank_transfer', 'reference' => $payload['reference'], 'idempotency_key' => 'w-'.Str::uuid()], $proof, $payload['actor_id']);

            return ['topup_id' => $topUp->id];
        })(),
        default => throw new InvalidArgumentException('Unknown action'),
    };
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (PaymentRefusal $e) {
    echo json_encode(['ok' => true, 'refused' => $e->errorCode]);   // a business refusal is a valid outcome of a race
} catch (CommercialAccountingException $e) {
    echo json_encode(['ok' => true, 'refused' => strtok($e->getMessage(), ':')]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
    exit(1);
} finally {
    @unlink($proofPath);
}
