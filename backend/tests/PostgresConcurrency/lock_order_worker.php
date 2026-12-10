<?php

use App\Domain\CommercialBilling\Subscriptions\FeatureGrantService;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceException;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentRefusal;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionReconciliationService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessFeatureGrant;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\LockOrderRecorder;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.pgsql.testing');
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== 'orderpilot_concurrency_test') {
    fwrite(STDERR, "Unsafe PostgreSQL concurrency worker configuration.\n");
    exit(2);
}

/*
| One stress worker: a seeded random mix of EVERY monthly money operation against a shared set of restaurants, racing the other workers,
| while a LockOrderRecorder checks the order of every transaction it runs. Business refusals are valid outcomes of a race; a PostgreSQL
| deadlock (40P01), a serialization failure or any unexpected exception is reported.
*/
[$script, $encoded, $barrier, $expected] = array_pad($argv, 4, null);
$payload = json_decode(base64_decode((string) $encoded), true, 512, JSON_THROW_ON_ERROR);
config([
    'commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.subscription.grace_hours' => 72, 'commercial_billing.subscription.invoice_lead_days' => 400,
    'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local',
]);
mt_srand((int) $payload['seed']);

$recorder = new LockOrderRecorder;
$recorder->start();
$proofBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true);
$accountId = (string) CommercialReceivingAccount::query()->where('method', 'bank_transfer')->where('is_active', true)->value('id');

DB::table('payment_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 30;
while ((int) DB::table('payment_worker_barriers')->where('barrier', $barrier)->count() < (int) $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the lock-order barrier.');
    }
    usleep(5000);
}

$payments = app(SubscriptionPaymentService::class);
$invoices = app(SubscriptionInvoiceService::class);
$subscriptions = app(SubscriptionService::class);
$recon = app(SubscriptionReconciliationService::class);
$grants = app(FeatureGrantService::class);
$admins = $payload['admins'];
$admin = fn (): string => $admins[mt_rand(0, count($admins) - 1)];
$counts = [];
$refused = [];
$errors = [];
$deadlocks = 0;

$proof = function () use ($proofBytes): UploadedFile {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lockorder-'.Str::uuid().'.png';
    file_put_contents($path, $proofBytes.Str::random(8));

    return new UploadedFile($path, 'proof.png', 'image/png', null, true);
};

for ($i = 0; $i < (int) $payload['iterations']; $i++) {
    $target = $payload['targets'][mt_rand(0, count($payload['targets']) - 1)];
    $businessId = $target['business_id'];
    $subId = $target['subscription_id'];
    $op = ['issue', 'issue', 'submit', 'submit', 'verify', 'verify', 'reject', 'reverse', 'reverse', 'void', 'comp', 'exception_open', 'exception_resolve', 'confirm_refund', 'reconcile', 'grant', 'revoke', 'cancel_end', 'cancel_now', 'schedule', 'reactivation'][mt_rand(0, 20)];
    if (in_array($op, ['cancel_end', 'cancel_now'], true) && mt_rand(0, 19) !== 0) {
        $op = 'submit';                                                        // cancellations end a restaurant's story: keep them rare
    }
    $counts[$op] = ($counts[$op] ?? 0) + 1;
    try {
        switch ($op) {
            case 'issue':
                $invoices->issueDue($subId, CarbonImmutable::now()->addDays(mt_rand(0, 90)));
                break;
            case 'reactivation':
                $invoices->issueReactivationInvoice($subId, $admin(), 'stress reactivation', CarbonImmutable::now()->addDays(mt_rand(60, 300)));
                break;
            case 'submit':
                $invoice = SubscriptionInvoice::query()->where('subscription_id', $subId)->where('status', 'open')->first();
                if ($invoice === null) {
                    break;
                }
                $payments->submit($businessId, (string) $invoice->id, [
                    'amount_minor' => (int) $invoice->amount_minor, 'receiving_account_id' => $accountId, 'reference' => 'STRESS-'.strtoupper(Str::random(10)),
                    'accepted_plan_version_id' => (string) $invoice->plan_version_id, 'accepted_amount_minor' => (int) $invoice->amount_minor, 'terms_acknowledged' => true,
                    'idempotency_key' => 'k-'.Str::uuid(),
                ], $proof(), $payload['owner_id']);
                break;
            case 'verify':
            case 'reject':
            case 'reverse':
                $status = ['verify' => 'pending_verification', 'reject' => 'pending_verification', 'reverse' => 'verified'][$op];
                $payment = SubscriptionPayment::query()->where('business_id', $businessId)->where('status', $status)->inRandomOrder()->first();
                if ($payment === null) {
                    break;
                }
                match ($op) {
                    'verify' => $payments->verify((string) $payment->id, $admin(), (int) $payment->amount_minor),
                    'reject' => $payments->reject((string) $payment->id, 'stress reject', $admin()),
                    'reverse' => $payments->reverse((string) $payment->id, 'stress reverse', $admin()),
                };
                break;
            case 'void':
                $invoice = SubscriptionInvoice::query()->where('subscription_id', $subId)->where('status', 'open')->first();
                if ($invoice !== null) {
                    $invoices->voidOpenInvoice((string) $invoice->id, $admin(), 'stress void');
                }
                break;
            case 'comp':
                $subscriptions->grantComplimentary($subId, 1, 'stress complimentary', $admin());
                break;
            case 'exception_open':
                $recon->open(['business_id' => $businessId, 'kind' => 'unmatched_receipt', 'amount_minor' => 123000, 'reason' => 'stress', 'payment_method' => 'bank_transfer', 'reference' => 'EXC-'.strtoupper(Str::random(10))], $admin());
                break;
            case 'exception_resolve':
                $exception = SubscriptionPaymentException::query()->where('business_id', $businessId)->where('status', 'open')->whereNull('resolution')->inRandomOrder()->first();
                if ($exception === null) {
                    break;
                }
                $how = ['dismiss', 'refund', 'link'][mt_rand(0, 2)];
                $recon->resolve((string) $exception->id, $how, match ($how) {
                    'dismiss' => ['reason' => 'stress dismiss'],
                    'refund' => ['payment_method' => 'bank_transfer', 'reference' => 'RFD-'.strtoupper(Str::random(10))],
                    'link' => ['invoice_id' => (string) (SubscriptionInvoice::query()->where('business_id', $businessId)->where('status', 'open')->value('id') ?? Str::uuid())],
                }, $admin());
                break;
            case 'confirm_refund':
                $exception = SubscriptionPaymentException::query()->where('business_id', $businessId)->where('status', 'open')->where('resolution', 'refunded_off_platform')->inRandomOrder()->first();
                if ($exception !== null) {
                    $recon->confirmRefund((string) $exception->id, $admin());
                }
                break;
            case 'reconcile':
                Artisan::call('subscriptions:reconcile');
                break;
            case 'grant':
                $grants->grant(Business::query()->findOrFail($businessId), ['analytics', 'table_ordering', 'menu_flyer_processing'][mt_rand(0, 2)], 'stress grant', CarbonImmutable::now()->addDays(3), $admin());
                break;
            case 'revoke':
                $grant = BusinessFeatureGrant::query()->where('business_id', $businessId)->whereNull('revoked_at')->inRandomOrder()->first();
                if ($grant !== null) {
                    $grants->revoke(Business::query()->findOrFail($businessId), (string) $grant->id, 'stress revoke', $admin());
                }
                break;
            case 'cancel_end':
                $subscriptions->cancelAtPeriodEnd($subId, 'stress cancel at end', $admin());
                break;
            case 'cancel_now':
                $subscriptions->cancelImmediately($subId, 'stress cancel now', $admin());
                break;
            case 'schedule':
                $subscriptions->cancelScheduledPlanChange($subId, 'stress unschedule', $admin());
                break;
        }
    } catch (PaymentRefusal|SubscriptionInvoiceException|SubscriptionException $e) {
        $refused[$e->errorCode] = ($refused[$e->errorCode] ?? 0) + 1;                    // a valid outcome of a race
    } catch (Illuminate\Database\QueryException $e) {
        if (in_array((string) $e->getCode(), ['40P01', '40001'], true)) {
            $deadlocks++;
            $errors[] = 'DEADLOCK/SERIALIZATION '.$e->getCode().': '.substr($e->getMessage(), 0, 300);
        } elseif (str_contains(strtolower($e->getMessage()), 'unique') || str_contains(strtolower($e->getMessage()), 'duplicate')) {
            $refused['db_unique'] = ($refused['db_unique'] ?? 0) + 1;                    // the database refusing a racing duplicate is the safety net working
        } else {
            $errors[] = get_class($e).' '.$e->getCode().': '.substr($e->getMessage(), 0, 300);
        }
    } catch (Throwable $e) {
        $errors[] = get_class($e).': '.substr($e->getMessage(), 0, 300);
    }
}

$recorder->stop();
echo json_encode([
    'ok' => $errors === [], 'counts' => $counts, 'refused' => $refused, 'errors' => $errors, 'deadlocks' => $deadlocks,
    'violations' => $recorder->violations(), 'transactions' => count($recorder->transactions()), 'sequences' => array_values(array_unique(array_map(fn ($s) => implode('>', $s), $recorder->sequences()))),
]);
exit($errors === [] ? 0 : 1);
