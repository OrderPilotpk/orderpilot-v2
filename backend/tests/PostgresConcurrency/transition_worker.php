<?php

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentRefusal;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Domain\CommercialBilling\Transitions\TransitionException;
use App\Models\Business;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use Carbon\CarbonImmutable;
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
config(['commercial_billing.monthly.transitions_enabled' => true, 'commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.subscription.invoice_lead_days' => 7, 'commercial_billing.subscription.grace_hours' => 72]);

DB::table('transition_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 15;
while ((int) DB::table('transition_worker_barriers')->where('barrier', $barrier)->count() < (int) $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the transition PostgreSQL barrier.');
    }
    usleep(10000);
}

try {
    $transitions = app(ModelTransitionService::class);
    $result = match ($payload['action']) {
        'execute' => ['status' => $transitions->execute($payload['transition_id'], CarbonImmutable::now(), null, false, null, null)->status],
        'execute_due' => $transitions->executeDue(),
        'retry' => ['status' => $transitions->retry($payload['transition_id'], $payload['actor_id'], 'PG retry')->status],
        'switch' => (function () use ($transitions, $payload) {
            $r = $transitions->switchNow($payload['business_id'], $payload['to'], $payload['actor_id'], 'Concurrent switch '.$payload['key'], $payload['key'], $payload['plan_version_id'] ?? null, $payload['pricing_choice'] ?? null);

            return ['transition_id' => $r['transition']->id, 'replayed' => $r['replayed']];
        })(),
        'schedule' => (function () use ($transitions, $payload) {
            $r = $transitions->schedule($payload['business_id'], $payload['actor_id'], 'Concurrent schedule', $payload['key'], 'payg_terms');

            return ['transition_id' => $r['transition']->id, 'replayed' => $r['replayed']];
        })(),
        'owner_schedule' => (function () use ($transitions, $payload) {
            $r = $transitions->scheduleAsOwner($payload['business_id'], $payload['actor_id'], $payload['key']);

            return ['transition_id' => $r['transition']->id, 'status' => $r['transition']->status, 'replayed' => $r['replayed']];
        })(),
        'owner_cancel' => ['status' => $transitions->cancelAsOwner($payload['transition_id'], $payload['actor_id'])->status],
        'owner_monthly' => (function () use ($transitions, $payload) {
            $r = $transitions->switchToMonthlyAsOwner($payload['business_id'], $payload['actor_id'], $payload['plan_version_id'], $payload['key']);

            return ['transition_id' => $r['transition']->id, 'status' => $r['transition']->status, 'replayed' => $r['replayed']];
        })(),
        'issue' => ['issued' => app(SubscriptionInvoiceService::class)->issueDue($payload['subscription_id'], CarbonImmutable::now('UTC')) !== null],
        'cancel_subscription' => ['cancel_at_period_end' => (bool) app(SubscriptionService::class)->cancelAtPeriodEnd($payload['subscription_id'], 'Customer asked to cancel', $payload['actor_id'])->cancel_at_period_end],
        'verify' => ['status' => app(SubscriptionPaymentService::class)->verify($payload['payment_id'], $payload['actor_id'], (int) $payload['amount'])->status],
        'order' => (function () use ($payload) {
            // The same shape as every order-creation site: under the business lock, the pin is read from the model in force.
            return DB::transaction(function () use ($payload) {
                $business = Business::withoutGlobalScopes()->whereKey($payload['business_id'])->lockForUpdate()->firstOrFail();
                $customer = Customer::create(['business_id' => $business->id, 'name' => 'PG', 'phone' => '+92300'.random_int(1000000, 9999999)]);
                $order = RestaurantOrder::create([
                    'business_id' => $business->id, 'commercial_model' => app(BillingModeService::class)->modelOrNull((string) $business->id), 'order_number' => 'PG-'.Str::upper(Str::random(10)),
                    'customer_id' => $customer->id, 'status' => 'new', 'fulfillment_type' => 'delivery', 'subtotal' => '1000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '1000.00',
                    'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(),
                ]);

                return ['order_id' => $order->id, 'pin' => $order->commercial_model];
            });
        })(),
        default => throw new InvalidArgumentException('Unknown action'),
    };
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (TransitionException|SubscriptionException $e) {
    echo json_encode(['ok' => true, 'refused' => $e->errorCode]);          // a business refusal is a valid outcome of a race
} catch (PaymentRefusal $e) {
    echo json_encode(['ok' => true, 'refused' => $e->errorCode]);
} catch (CommercialAccountingException $e) {
    echo json_encode(['ok' => true, 'refused' => strtok($e->getMessage(), ':')]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
    exit(1);
}
