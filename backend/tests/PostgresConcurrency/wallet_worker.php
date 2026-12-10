<?php

use App\Domain\Business\Services\BusinessApprovalService;
use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Access\CommercialFinanceIncidentService;
use App\Domain\CommercialBilling\Admin\PrepaidAdminReadService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\Contribution\AiProviderInvoiceService;
use App\Domain\CommercialBilling\Entitlements\AddonPurchaseService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\CommissionRefundService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\WhatsApp\Billing\WhatsAppBillingOwnershipService;
use App\Domain\WhatsApp\Services\MetaBillingStatusRecorder;
use App\Models\Business;
use App\Models\RestaurantOrder;
use App\Models\WhatsAppConnection;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.pgsql.testing');
$app->make(Kernel::class)->bootstrap();

config(['commercial_billing.prepaid_enabled' => true]);

if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== 'orderpilot_concurrency_test') {
    fwrite(STDERR, "Unsafe PostgreSQL concurrency worker configuration.\n");
    exit(2);
}

[$script, $encoded, $barrier, $expected] = array_pad($argv, 4, null);
$payload = json_decode(base64_decode((string) $encoded), true, 512, JSON_THROW_ON_ERROR);
$expected = (int) $expected;

// A job may switch commercial billing settings for its own process (e.g. the Phase 3 commission terms). Only that namespace.
foreach ((array) ($payload['config'] ?? []) as $key => $value) {
    if (! str_starts_with((string) $key, 'commercial_billing.') && ! str_starts_with((string) $key, 'commercial_notifications.') && ! in_array((string) $key, ['services.meta.billing_capture_enabled', 'services.meta.free_service_messages_per_number_month'], true)) {
        fwrite(STDERR, 'Refusing a config key outside the billing / notification namespaces.
');
        exit(2);
    }
    config([$key => $value]);
}

// Every worker announces itself and waits until all of them are here, so the operations really start together.
DB::table('wallet_worker_barriers')->insert(['barrier' => $barrier, 'worker_id' => (string) Str::uuid(), 'created_at' => now()]);
$deadline = microtime(true) + 15;
while ((int) DB::table('wallet_worker_barriers')->where('barrier', $barrier)->count() < $expected) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the wallet PostgreSQL barrier.');
    }
    usleep(5000);
}

try {
    $wallet = app(WalletService::class);
    $result = match ($payload['action']) {
        'reserve' => (function () use ($wallet, $payload) {
            $out = $wallet->reserve($payload['business_id'], (int) $payload['amount_minor'], 'restaurant_order', $payload['source_id'], $payload['key']);

            return ['transaction_id' => $out['transaction']->id, 'replayed' => $out['replayed']];
        })(),
        'settle' => (function () use ($wallet, $payload) {
            $out = $wallet->settle($payload['business_id'], 'restaurant_order', $payload['source_id'], (int) $payload['amount_minor'], $payload['key']);

            return ['transaction_id' => $out['transaction']->id];
        })(),
        'release' => (function () use ($wallet, $payload) {
            $out = $wallet->release($payload['business_id'], 'restaurant_order', $payload['source_id'], $payload['key']);

            return ['transaction_id' => $out['transaction']->id];
        })(),
        'resize' => (function () use ($wallet, $payload) {
            $out = $wallet->resize($payload['business_id'], 'restaurant_order', $payload['source_id'], (int) $payload['amount_minor'], $payload['key']);

            return ['transaction_id' => $out['transaction']->id];
        })(),
        'approve_business' => (function () use ($payload) {
            $result = app(BusinessApprovalService::class)->approve($payload['business_id'], [], $payload['admin_id']);

            return ['approval_status' => $result->business->approval_status, 'trial_ends_at' => $result->business->trial_ends_at?->toIso8601String(), 'pricing' => $result->pricing];
        })(),
        'reject_business' => (function () use ($payload) {
            return ['approval_status' => app(BusinessApprovalService::class)->reject($payload['business_id'])->approval_status];
        })(),
        'verify_topup' => (function () use ($payload) {
            $topUp = app(WalletTopUpService::class)->verify($payload['topup_id'], $payload['admin_id']);

            return ['topup_id' => $topUp->id, 'status' => $topUp->status];
        })(),
        'reverse_topup' => (function () use ($payload) {
            $topUp = app(WalletTopUpService::class)->reverse($payload['topup_id'], 'Parallel reversal', $payload['admin_id']);

            return ['topup_id' => $topUp->id, 'status' => $topUp->status];
        })(),
        'submit_topup' => (function () use ($payload) {
            $path = tempnam(sys_get_temp_dir(), 'wallet-proof-');
            file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==').$payload['salt']);
            $file = new UploadedFile($path, 'proof.png', 'image/png', null, true);
            $business = Business::query()->findOrFail($payload['business_id']);
            $topUp = app(WalletTopUpService::class)->submit($business, [
                'amount_minor' => 50000, 'payment_method' => 'jazzcash', 'reference' => $payload['reference'], 'idempotency_key' => $payload['key'],
            ], $file, $payload['actor_id']);

            return ['topup_id' => $topUp->id];
        })(),
        'legacy_submit' => (function () use ($payload) {
            $payment = app(CommercialPaymentService::class)->submit($payload['business_id'], [
                'amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => $payload['method'] ?? 'jazzcash',
                'external_reference' => $payload['reference'], 'idempotency_key' => $payload['key'],
            ], 'pg-weekly-owner');

            return ['payment_id' => $payment->id];
        })(),
        'switch_mode' => (function () use ($payload) {
            $mode = app(BillingModeService::class)->switchToPrepaid($payload['business_id'], $payload['admin_id'], 'Parallel switch');

            return ['mode_id' => $mode->id];
        })(),
        'payg_update' => (function () use ($payload) {
            $row = app(PaygPricingSettingsService::class)->update(
                ['commission_basis_points' => $payload['commission'], 'max_fee_minor' => 7500, 'minimum_topup_minor' => 50000], 'Parallel PAYG change', $payload['admin_id'],
            );

            return ['version' => $row->version];
        })(),
        'payg_refresh' => (function () use ($payload) {
            $business = Business::query()->findOrFail($payload['business_id']);
            $version = app(PaygPricingResolver::class)->versionForNewOrder($business, now());

            return ['version_id' => $version->id];
        })(),
        'reserve_order' => (function () use ($payload) {
            $order = RestaurantOrder::withoutGlobalScopes()->findOrFail($payload['order_id']);
            $out = app(WalletOrderLifecycle::class)->reserveForOrder($order);

            return ['reservation_id' => $out['reservation']->id ?? null];
        })(),
        'financialize_ai_calls' => (function () {
            Artisan::call('ai:financialize-provider-calls');

            return ['output' => trim(Artisan::output())];
        })(),
        'record_ai_invoice' => (function () use ($payload) {
            $record = app(AiProviderInvoiceService::class)->record(
                $payload['provider'], Carbon::parse($payload['period_start']), Carbon::parse($payload['period_end']),
                $payload['amount_usd'], $payload['reference'], null, $payload['admin_id'], $payload['supersedes_id'] ?? null,
            );

            return ['id' => (string) $record->id];
        })(),
        'refund_commission' => (function () use ($payload) {
            $result = app(CommissionRefundService::class)->refund(
                $payload['business_id'], $payload['order_id'], 'incorrect_charge', 'Parallel refund', $payload['key'], $payload['admin_id'],
            );

            return ['reversal_transaction_id' => $result->reversalTransactionId, 'replayed' => $result->replayed];
        })(),
        'complete_order' => (function () use ($payload) {
            $order = RestaurantOrder::withoutGlobalScopes()->findOrFail($payload['order_id']);
            $done = app(RestaurantOrderActionService::class)->complete($order);

            return ['status' => $done->status];
        })(),
        'cancel_order' => (function () use ($payload) {
            $order = RestaurantOrder::withoutGlobalScopes()->findOrFail($payload['order_id']);
            $done = app(RestaurantOrderActionService::class)->cancel($order, 'Parallel cancellation');

            return ['status' => $done->status];
        })(),
        // Phase 5: the real capture path for a batch of Meta statuses (capture switched on for this action only).
        'record_meta_statuses' => (function () use ($payload) {
            config(['services.meta.billing_capture_enabled' => true]);
            $connection = WhatsAppConnection::withoutGlobalScopes()->findOrFail($payload['connection_id']);
            // A large batch arrives as a file (Windows caps a command line at 32K characters), only from the system temp dir.
            $file = realpath((string) $payload['statuses_file']);
            if ($file === false || ! str_starts_with($file, realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR)) {
                throw new InvalidArgumentException('Refusing a statuses file outside the temp directory.');
            }
            $statuses = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $outcomes = array_map(fn (array $status) => app(MetaBillingStatusRecorder::class)->record($connection, $payload['phone_number_id'], $status), $statuses);

            return ['outcomes' => array_count_values($outcomes)];
        })(),
        'set_whatsapp_owner' => (function () use ($payload) {
            $record = app(WhatsAppBillingOwnershipService::class)->set(
                $payload['business_id'], $payload['phone_number_id'], $payload['owner'], isset($payload['effective_from']) ? Carbon::parse($payload['effective_from']) : null, 'Parallel owner change', $payload['admin_id'],
            );

            return ['id' => (string) $record->id];
        })(),
        // Phase 6: a paid add-on purchase (enable it for this process with config commercial_billing.addon_purchases_enabled).
        'purchase_addon' => (function () use ($payload) {
            $out = app(AddonPurchaseService::class)->purchase($payload['business_id'], $payload['sku'], $payload['key'], null);

            return ['id' => (string) $out['purchase']->id, 'replayed' => $out['replayed'], 'starts' => $out['purchase']->period_starts_at->toIso8601String()];
        })(),
        // Phase 7: a scheduled commercial access reconciliation (switch the lifecycle on with config commercial_billing.access_lifecycle.*).
        'reconcile_access' => (function () use ($payload) {
            $transition = app(CommercialAccessLifecycle::class)->reconcile($payload['business_id'], CommercialAccessLifecycle::TRIGGER_SCHEDULE);

            return ['transition_id' => $transition?->id, 'to_state' => $transition?->to_state];
        })(),
        // Phase 7 review: SuperAdmin acknowledgement / resolution of a finance incident.
        'acknowledge_incident' => (function () use ($payload) {
            $out = app(CommercialFinanceIncidentService::class)->acknowledge($payload['incident_id'], $payload['note'], $payload['admin_id']);

            return ['status' => $out['incident']->status(), 'replayed' => $out['replayed']];
        })(),
        'resolve_incident' => (function () use ($payload) {
            $out = app(CommercialFinanceIncidentService::class)->resolve($payload['incident_id'], $payload['reason'], $payload['admin_id']);

            return ['status' => $out['incident']->status(), 'replayed' => $out['replayed']];
        })(),
        // Phase 9: money moving (a hold, then a settlement or a release, each its own transaction) while reports are read.
        'ledger_churn' => (function () use ($wallet, $payload) {
            $rounds = 0;
            for ($i = 0; $i < (int) $payload['rounds']; $i++) {
                $source = (string) Str::uuid();
                $wallet->reserve($payload['business_id'], 100, 'restaurant_order', $source, 'churn-h-'.$source);
                if ($i % 2 === 0) {
                    $wallet->settle($payload['business_id'], 'restaurant_order', $source, 100, 'churn-s-'.$source);
                } else {
                    $wallet->release($payload['business_id'], 'restaurant_order', $source, 'churn-r-'.$source);
                }
                $rounds++;
            }

            return ['rounds' => $rounds];
        })(),
        // Phase 9: the SuperAdmin PAYG reports, read repeatedly. A read that shows the wallet and its ledger disagreeing is counted.
        'read_prepaid' => (function () use ($payload) {
            $read = app(PrepaidAdminReadService::class);
            $business = Business::withoutGlobalScopes()->findOrFail($payload['business_id']);
            $inconsistent = 0;
            $reads = 0;
            for ($i = 0; $i < (int) $payload['reads']; $i++) {
                $detail = $read->detail($business);
                $row = collect($read->restaurants(['search' => $business->name, 'per_page' => 50])->items())->firstWhere('id', (string) $business->id);
                $read->overview();
                $bad = ! $detail['ledger']['matches_wallet'] || ! $detail['ledger']['integrity']['ok']
                    || in_array('ledger_mismatch', $row['anomalies'] ?? ['row_missing'], true) || in_array((string) $business->id, $read->mismatchedBusinessIds([(string) $business->id]), true);
                $inconsistent += $bad ? 1 : 0;
                $reads++;
            }

            return ['reads' => $reads, 'inconsistent' => $inconsistent];
        })(),
        // B2: a notification event recorded by many processes at once (config commercial_notifications.mode).
        'notify_record' => (function () use ($payload) {
            $event = app(\App\Domain\CommercialBilling\Notifications\PaygNotificationRecorder::class)->record([
                'business_id' => $payload['business_id'], 'kind' => $payload['kind'], 'dedupe_key' => $payload['dedupe_key'],
                'occurred_at' => \Carbon\CarbonImmutable::now(), 'facts' => ['trial_ends_at' => $payload['trial_ends_at']],
            ]);

            return ['event_id' => $event?->id, 'snapshot_hash' => $event ? md5(json_encode($event->facts['recipient_snapshot'] ?? null)) : null];
        })(),
        // B2: the whole scheduled pass in many processes; the transport only records a row (nothing is ever sent).
        'notify_run' => (function () {
            // Deliveries are dispatched as queued jobs: run them inline in this process. The worker must not depend on the caller's
            // QUEUE_CONNECTION (a worker started without a .env.pgsql.testing file falls back to the `database` queue, where the
            // job would sit unprocessed and the delivery would stay pending).
            config(['queue.default' => 'sync']);
            app()->bind(\App\Domain\CommercialBilling\Notifications\PaygNoticeTransport::class, fn () => new class implements \App\Domain\CommercialBilling\Notifications\PaygNoticeTransport
            {
                public function send(\App\Models\CommercialNotificationDelivery $delivery, \App\Models\CommercialNotificationEvent $event, \App\Models\User $recipient, string $businessName): void
                {
                    DB::table('notify_worker_sends')->insert(['delivery_id' => $delivery->id, 'at' => now()]);
                }
            });

            return app(\App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor::class)->run();
        })(),
        // Launch audit: the same client idempotency key sent by many processes at once for one cart.
        'create_order_from_cart' => (function () use ($payload) {
            $out = app(\App\Domain\Restaurant\Services\RestaurantOrderService::class)->createFromCart(
                $payload['business_id'], $payload['conversation_id'],
                ['fulfillment_type' => 'delivery', 'delivery_address' => 'Test Address 123', 'payment_method' => 'cod'],
                $payload['key'],
                \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue($payload['business_id'], $payload['conversation_id'], \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER),
            );

            return ['order_id' => $out['order_id'], 'order_number' => $out['order_number']];
        })(),
        default => throw new InvalidArgumentException('Unknown wallet worker action.'),
    };
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'error' => $exception->getMessage(), 'class' => $exception::class], JSON_THROW_ON_ERROR);
    exit(1);
}
