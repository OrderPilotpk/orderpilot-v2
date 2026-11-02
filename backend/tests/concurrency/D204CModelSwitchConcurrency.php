<?php

// Run only against an explicitly provisioned local PostgreSQL disposable database:
// D204C_DISPOSABLE_PG=1, DB_URL empty, D204C_IDENTITY_FILE and DB_* set for this run.
// Every parent and spawned PHP worker repeats the connection identity checks.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\SubscriptionBilling\BusinessOperationalHoldService;
use App\Domain\SubscriptionBilling\BusinessStaffSeatService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\CalendarBillingAnchor;
use App\Domain\SubscriptionBilling\MonthlyBillingStatusDto;
use App\Domain\SubscriptionBilling\NoTrialSubscriptionInitializer;
use App\Domain\SubscriptionBilling\SubscriptionBillingReadService;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentProof;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (getenv('D204C_NEGATIVE_CONFIG_URL') === '1') {
    config()->set('database.connections.pgsql.url', 'postgresql://synthetic.invalid/no-database');
}

function d204cFail(string $message): never { throw new RuntimeException($message); }
function d204cAssert(bool $condition, string $message): void { if (! $condition) d204cFail($message); }

function d204cSafeDatabase(): void
{
    $root = realpath(dirname(__DIR__, 2));
    $markerPath = (string) getenv('D204C_IDENTITY_FILE');
    $markerRealPath = $markerPath !== '' ? realpath($markerPath) : false;
    if (! $root || ! $markerRealPath || dirname($markerRealPath) !== $root
        || ! preg_match('/^\.tmp-d204c-identity-[a-f0-9]{32}\.json$/D', basename($markerRealPath))) {
        d204cFail('D204C safety: local run-specific identity file is required.');
    }
    $marker = json_decode((string) file_get_contents($markerRealPath), true);
    if (! is_array($marker) || ! preg_match('/^[a-f0-9]{32}$/D', (string) ($marker['run_id'] ?? ''))
        || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['nonce'] ?? ''))
        || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['container_id'] ?? ''))
        || ! preg_match('/^sha256:[a-f0-9]{64}$/D', (string) ($marker['image_id'] ?? ''))
        || ! filter_var($marker['server_address'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        || ! ctype_digit((string) ($marker['host_port'] ?? ''))
        || (int) $marker['host_port'] < 1 || (int) $marker['host_port'] > 65535) {
        d204cFail('D204C safety: identity marker is malformed.');
    }
    $database = 'orderpilot_d204c_'.$marker['run_id'].'_test';
    $role = 'd204c_test_role';
    $pgsql = config('database.connections.pgsql');
    if (getenv('D204C_DISPOSABLE_PG') !== '1' || getenv('APP_ENV') !== 'testing'
        || app()->configurationIsCached() || file_exists(dirname(__DIR__, 2).'/bootstrap/cache/config.php')) {
        d204cFail('D204C safety: explicit opt-in, testing environment and uncached Laravel configuration are required.');
    }
    if (trim((string) getenv('DB_URL')) !== '' || trim((string) env('DB_URL')) !== '' || trim((string) ($pgsql['url'] ?? '')) !== '') {
        d204cFail('D204C safety: DB_URL is forbidden.');
    }
    $connectionChecks = [
        'process_driver' => getenv('DB_CONNECTION') === 'pgsql',
        'laravel_default' => config('database.default') === 'pgsql',
        'configured_driver' => ($pgsql['driver'] ?? null) === 'pgsql',
        'process_host' => getenv('DB_HOST') === '127.0.0.1',
        'configured_host' => ($pgsql['host'] ?? null) === '127.0.0.1',
        'process_port' => getenv('DB_PORT') === (string) $marker['host_port'],
        'configured_port' => (string) ($pgsql['port'] ?? '') === (string) $marker['host_port'],
        'process_database' => getenv('DB_DATABASE') === $database,
        'configured_database' => ($pgsql['database'] ?? null) === $database,
        'process_role' => getenv('DB_USERNAME') === $role,
        'configured_role' => ($pgsql['username'] ?? null) === $role,
        'run_password_sentinel' => hash_equals((string) $marker['nonce'], (string) getenv('DB_PASSWORD'))
            && hash_equals((string) $marker['nonce'], (string) ($pgsql['password'] ?? '')),
    ];
    $failedChecks = array_keys(array_filter($connectionChecks, static fn (bool $passed): bool => ! $passed));
    if ($failedChecks !== []) {
        d204cFail('D204C safety: effective Laravel configuration is not the approved local test connection (failed checks: '.implode(', ', $failedChecks).').');
    }
    if (($marker['database'] ?? null) !== $database || ($marker['role'] ?? null) !== $role
        || getenv('D204C_TEST_CONTAINER_ID') !== $marker['container_id']
        || getenv('D204C_TEST_IMAGE_ID') !== $marker['image_id']
        || getenv('D204C_TEST_SERVER_ADDRESS') !== $marker['server_address']
        || getenv('D204C_TEST_HOST_PORT') !== $marker['host_port']) {
        d204cFail('D204C safety: run-specific container and database identity do not match.');
    }
    $connection = DB::connection('pgsql');
    $effective = $connection->getConfig();
    if (trim((string) ($effective['url'] ?? '')) !== '' || ($effective['host'] ?? null) !== '127.0.0.1'
        || (string) ($effective['port'] ?? '') !== (string) $marker['host_port']
        || ($effective['database'] ?? null) !== $database || ($effective['username'] ?? null) !== $role
        || ! hash_equals((string) $marker['nonce'], (string) ($effective['password'] ?? ''))) {
        d204cFail('D204C safety: resolved PostgreSQL connection differs from the approved settings.');
    }
    $actual = $connection->selectOne('SELECT current_database() AS database_name, current_user AS role_name, host(inet_server_addr()) AS server_address, inet_server_port() AS server_port, current_setting(\'transaction_isolation\') AS isolation');
    $identity = $connection->selectOne('SELECT system_identifier FROM pg_control_system()');
    $provisioned = $connection->selectOne('SELECT run_id, nonce, system_identifier, container_id, image_id, host_port, server_address FROM d204c_test_identity');
    $roleInfo = $connection->selectOne('SELECT rolsuper::text AS is_super, rolcreatedb::text AS can_create_db, rolcreaterole::text AS can_create_role FROM pg_roles WHERE rolname = current_user');
    if ($actual?->database_name !== $database || $actual?->role_name !== $role
        || $actual?->server_address !== $marker['server_address'] || (string) $actual?->server_port !== '5432'
        || $actual?->isolation !== 'read committed'
        || (string) $identity?->system_identifier !== (string) $marker['system_identifier']
        || $provisioned?->run_id !== $marker['run_id'] || ! hash_equals($marker['nonce'], (string) $provisioned?->nonce)
        || (string) $provisioned?->system_identifier !== (string) $marker['system_identifier']
        || $provisioned?->container_id !== $marker['container_id'] || $provisioned?->image_id !== $marker['image_id']
        || $provisioned?->host_port !== $marker['host_port'] || $provisioned?->server_address !== $marker['server_address']
        || $roleInfo?->is_super !== 'false' || $roleInfo?->can_create_db !== 'false' || $roleInfo?->can_create_role !== 'false') {
        d204cFail('D204C safety: actual PostgreSQL server, role, isolation or run marker does not match.');
    }
}

try {
    d204cSafeDatabase();
} catch (Throwable $exception) {
    $message = str_starts_with($exception->getMessage(), 'D204C safety:')
        ? $exception->getMessage()
        : 'D204C safety: database identity verification failed ('.get_class($exception).').';
    fwrite(STDERR, 'D204C_REFUSED: '.$message.PHP_EOL);
    exit(1);
}

// Bound every database operation on the verified disposable connection, including workers.
DB::connection('pgsql')->statement("SET lock_timeout = '5s'");
DB::connection('pgsql')->statement("SET statement_timeout = '20s'");
Carbon::setTestNow();
CarbonImmutable::setTestNow();

$mode = $argv[1] ?? '';
if ($mode === 'guard') { echo "D204C_DISPOSABLE_IDENTITY_VERIFIED\n"; exit(0); }
if ($mode === 'migrate') {
    $exit = Artisan::call('migrate', ['--force' => true]);
    echo Artisan::output();
    exit($exit);
}

function d204cFixture(string $prefix, int $price = 500000): array
{
    $business = Business::create([
        'name' => "D204C {$prefix}",
        'slug' => 'd204c-'.Str::lower(Str::random(12)),
        'type' => 'restaurant',
        'phone' => '+923001234567',
        'currency' => 'PKR',
        'timezone' => 'Asia/Karachi',
        'is_active' => true,
        'approval_status' => 'approved',
    ]);
    app(BillingContractService::class)->create(
        $business->id,
        BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
        CarbonImmutable::parse('2026-01-01 UTC'),
        'Monthly contract'
    );
    $plan = Plan::create([
        'id' => 'plan-'.Str::lower(Str::random(10)),
        'name' => "Plan {$prefix}",
        'slug' => 'plan-'.Str::lower(Str::random(10)),
        'price_monthly' => 0,
        'currency' => 'PKR',
        'max_staff_users' => 5,
        'features' => ['online_ordering', 'pos_terminal'],
        'is_public' => true,
        'is_active' => true,
    ]);
    $version = app(SubscriptionPlanVersionService::class)->create(
        $plan->id,
        ['price_minor' => $price, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => ['online_ordering']],
        CarbonImmutable::parse('2026-01-01 UTC'),
        "v1-{$prefix}"
    );
    $admin = User::create([
        'name' => "Admin {$prefix}",
        'email' => "admin-{$prefix}-".Str::lower(Str::random(8)).'@example.test',
        'password' => \Illuminate\Support\Facades\Hash::make(Str::random(48)),
        'is_superadmin' => true,
    ]);

    return [
        'business_id' => $business->id,
        'plan_id' => $plan->id,
        'version_id' => $version->id,
        'admin_id' => $admin->id,
    ];
}

function d204cWork(string $op, array $payload): array
{
    if ($op === 'initialize_retry') {
        try {
            DB::transaction(function () use ($payload): void {
                app(NoTrialSubscriptionInitializer::class)->initialize($payload['business_id'], $payload['version_id'], CarbonImmutable::parse($payload['effective_at']), $payload['admin_id']);
                throw new RuntimeException('D204C_INJECTED_TRANSACTION_ROLLBACK');
            });
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'D204C_INJECTED_TRANSACTION_ROLLBACK') throw $exception;
        }
        return d204cWork('initialize', $payload);
    }
    if ($op === 'initialize_rollback') {
        DB::beginTransaction();
        try {
            app(NoTrialSubscriptionInitializer::class)->initialize($payload['business_id'], $payload['version_id'], CarbonImmutable::parse($payload['effective_at']), $payload['admin_id']);
            file_put_contents($payload['control'].'/transaction-open', 'ready');
            $deadline = microtime(true) + 10;
            while (! file_exists($payload['control'].'/release-rollback') && microtime(true) < $deadline) usleep(20000);
            if (! file_exists($payload['control'].'/release-rollback')) d204cFail('Rollback barrier timed out.');
            DB::rollBack();
            return ['rolled_back' => true];
        } finally {
            if (DB::transactionLevel() > 0) DB::rollBack();
        }
    }
    if ($op === 'initialize') {
        $sub = app(NoTrialSubscriptionInitializer::class)->initialize(
            $payload['business_id'],
            $payload['version_id'],
            CarbonImmutable::parse($payload['effective_at']),
            $payload['admin_id']
        );
        return [
            'subscription_id' => $sub->id,
            'status' => $sub->status,
            'period_start' => $sub->current_period_start->toIso8601String(),
            'period_end' => $sub->current_period_end->toIso8601String(),
        ];
    }

    if ($op === 'verify_payment') {
        $sub = isset($payload['subscription_id'])
            ? BusinessSubscription::find($payload['subscription_id'])
            : BusinessSubscription::where('business_id', $payload['business_id'])->first();
        if ($sub === null) return ['unavailable' => 'subscription'];
        $invoice = SubscriptionInvoice::where('subscription_id', $sub->id)->first();
        if ($invoice === null) return ['unavailable' => 'invoice'];
        $account = CommercialReceivingAccount::firstOrCreate(
            ['method' => 'bank_transfer', 'label' => 'Bank'],
            ['provider_name' => 'Test Bank', 'account_title' => 'OrderPilot', 'account_number' => '123456', 'is_active' => true, 'display_order' => 1]
        );
        $payment = app(SubscriptionPaymentService::class)->submit(
            $sub->business_id,
            [
                'amount_minor' => (int) $invoice->final_payable_minor,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'PAY-'.Str::random(8),
                'idempotency_key' => (string) Str::uuid(),
            ],
            $payload['admin_id']
        );
        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $payment->id,
            'business_id' => $sub->business_id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/'.$payment->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $payment->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => $payload['admin_id'],
        ]);
        app(SubscriptionPaymentService::class)->verify(
            $payment->id,
            [['invoice_id' => $invoice->id, 'amount_minor' => (int) $invoice->final_payable_minor]],
            $payload['admin_id']
        );
        $updatedSub = ! empty($payload['skip_lifecycle'])
            ? $sub->fresh()
            : app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now(), $payload['admin_id']);
        return [
            'payment_id' => $payment->id,
            'invoice_status' => $invoice->fresh()->invoice_status,
            'collection_status' => $invoice->fresh()->collection_status,
            'subscription_status' => $updatedSub->status,
        ];
    }

    if ($op === 'decide_access') {
        $business = Business::findOrFail($payload['business_id']);
        $decision = app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        return [
            'allowed' => $decision['allowed'],
            'reason_code' => $decision['reason_code'],
            'restriction_codes' => $decision['restriction_codes'],
        ];
    }

    if ($op === 'operational_hold') {
        return app(BusinessOperationalHoldService::class)->confirm(
            Business::findOrFail($payload['business_id']), $payload['hold'], $payload['reason'],
            $payload['idempotency_key'], $payload['state_version'], $payload['admin_id']
        );
    }

    if ($op === 'lifecycle') {
        $sub = app(SubscriptionLifecycleService::class)->evaluate($payload['subscription_id'], CarbonImmutable::now(), $payload['admin_id']);
        return ['status' => $sub->status];
    }

    if ($op === 'reverse_payment') {
        $payment = app(SubscriptionPaymentService::class)->reverse($payload['payment_id'], 'Disposable PostgreSQL concurrency reversal', $payload['admin_id']);
        return ['status' => $payment->status];
    }

    if ($op === 'reconcile_ppo') {
        $result = app(\App\Domain\CommercialBilling\CommercialCutoffReconciliationService::class)->reconcile(
            Business::findOrFail($payload['business_id']),
            CarbonImmutable::parse($payload['period_start']),
            CarbonImmutable::parse($payload['cutoff']),
            $payload['admin_id'],
            'Disposable PostgreSQL PPO reconciliation race'
        );
        return ['closable' => $result['after']['closable'] ?? false];
    }

    if ($op === 'switch_model') {
        $result = app(\App\Domain\Billing\BillingModelSwitchService::class)->confirm(
            Business::findOrFail($payload['business_id']), $payload['target_model'], $payload['version_id'] ?? null,
            $payload['reason'], $payload['idempotency_key'], $payload['state_version'], $payload['admin_id']
        );
        return ['contract_id' => $result['new_contract_id'], 'effective_at' => $result['effective_at']];
    }
    if ($op === 'bill_order') {
        $entry = app(\App\Domain\CommercialBilling\CommercialOrderBillingService::class)->process($payload['order_id']);
        return ['entry_id' => $entry?->id];
    }
    if ($op === 'complete_order') {
        \Illuminate\Support\Facades\Bus::fake();
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Event::fake();
        $order = app(\App\Domain\Restaurant\Services\RestaurantOrderActionService::class)->complete(\App\Models\RestaurantOrder::findOrFail($payload['order_id']));
        return ['completed_at' => $order->completed_at?->toIso8601String()];
    }
    if ($op === 'issue_renewal') {
        $sub = BusinessSubscription::findOrFail($payload['subscription_id']);
        $end = app(CalendarBillingAnchor::class)->nextBoundary(CarbonImmutable::instance($sub->current_period_end), (int) $sub->billing_anchor_day, 'Asia/Karachi');
        $invoice = app(SubscriptionInvoiceService::class)->issueRenewal($sub, CarbonImmutable::now(), $end, $payload['admin_id']);
        return ['invoice_id' => $invoice->id];
    }
    d204cFail('Unknown worker operation: '.$op);
}

if ($mode === 'worker') {
    $op = $argv[2] ?? '';
    $payload = json_decode(base64_decode($argv[3] ?? '', true) ?: '', true);
    $control = $argv[4] ?? '';
    $slot = $argv[5] ?? 'worker';
    if (! is_array($payload) || ! is_dir($control)) d204cFail('Worker payload/control directory invalid.');
    file_put_contents($control.'/ready-'.$slot, 'ready');
    for ($i = 0; $i < 200 && ! file_exists($control.'/go'); $i++) usleep(50000);
    if (! file_exists($control.'/go')) d204cFail('Worker launch barrier timed out.');
    try { echo json_encode(['ok' => true, 'result' => d204cWork($op, $payload)], JSON_UNESCAPED_SLASHES).PHP_EOL; }
    catch (Throwable $exception) { echo json_encode(['ok' => false, 'error' => $exception->getMessage(), 'code' => $exception->getCode()], JSON_UNESCAPED_SLASHES).PHP_EOL; }
    exit(0);
}

function d204cControlDir(): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'d204c-'.Str::random(16);
    if (! mkdir($dir)) d204cFail('Could not create worker control directory.');
    return $dir;
}

$GLOBALS['d204c_active_workers'] = [];
register_shutdown_function(function (): void {
    foreach ($GLOBALS['d204c_active_workers'] as $worker) {
        if (is_resource($worker['process'])) proc_terminate($worker['process']);
        foreach ($worker['pipes'] as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($worker['process'])) proc_close($worker['process']);
    }
    $GLOBALS['d204c_active_workers'] = [];
});

function d204cRelease(string $dir): void { file_put_contents($dir.'/go', 'go'); }

function d204cSpawn(string $op, array $payload, string $dir, string $slot): array
{
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' worker '.escapeshellarg($op).' '.escapeshellarg(base64_encode(json_encode($payload))).' '.escapeshellarg($dir).' '.escapeshellarg($slot);
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) d204cFail('Could not start a separate PostgreSQL application worker.');
    $deadline = microtime(true) + 10;
    while (! file_exists($dir.'/ready-'.$slot) && microtime(true) < $deadline) usleep(20000);
    if (! file_exists($dir.'/ready-'.$slot)) {
        proc_terminate($process);
        foreach ($pipes as $pipe) fclose($pipe);
        proc_close($process);
        d204cFail('Application worker did not become ready.');
    }
    $worker = ['process' => $process, 'pipes' => $pipes, 'slot' => $slot, 'dir' => $dir, 'op' => $op];
    $GLOBALS['d204c_active_workers'][$slot] = $worker;
    return $worker;
}

function d204cCollect(array $worker): array
{
    foreach ($worker['pipes'] as $pipe) stream_set_blocking($pipe, false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + 30;
    do {
        $stdout .= stream_get_contents($worker['pipes'][1]);
        $stderr .= stream_get_contents($worker['pipes'][2]);
        $status = proc_get_status($worker['process']);
        if (! $status['running']) break;
        usleep(20000);
    } while (microtime(true) < $deadline);
    if ($status['running']) {
        proc_terminate($worker['process']);
        $stdout .= stream_get_contents($worker['pipes'][1]);
        $stderr .= stream_get_contents($worker['pipes'][2]);
    }
    fclose($worker['pipes'][1]); fclose($worker['pipes'][2]);
    $closed = proc_close($worker['process']);
    unset($GLOBALS['d204c_active_workers'][$worker['slot']]);
    $exit = $status['exitcode'] >= 0 ? $status['exitcode'] : $closed;
    @unlink($worker['dir'].'/ready-'.$worker['slot']);
    // Keep the shared release barrier until every spawned worker has passed it.
    if (count(glob($worker['dir'].'/ready-*')) === 0) {
        @unlink($worker['dir'].'/go');
        @rmdir($worker['dir']);
    }
    if ($status['running']) d204cFail('Application worker exceeded 30-second deadline for '.$worker['op'].': '.trim($stderr));
    $result = json_decode(trim($stdout), true);
    if (! is_array($result)) d204cFail('Worker returned invalid output for '.$worker['op'].': '.trim($stderr).' '.trim($stdout));
    $result['exit_code'] = $exit;
    if ($stderr !== '') $result['stderr'] = trim($stderr);
    if ($exit !== 0) d204cFail('Application worker exited unsuccessfully for '.$worker['op'].': '.trim($stderr));
    return $result;
}

function d204cReport(string $name, array $details = []): void
{
    echo $name.' PASS '.json_encode($details, JSON_UNESCAPED_SLASHES).PHP_EOL;
}

function d204cPpoFixture(string $name): array
{
    $fixture = d204cFixture($name);
    BusinessBillingContract::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->update(['billing_model' => 'pay_per_order']);
    app(\App\Domain\CommercialBilling\CommercialPricingVersionService::class)->create($fixture['business_id'], [
        'rate_basis_points' => 1000, 'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
        'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => '2026-01-01 UTC',
    ]);
    return $fixture;
}

function d204cOrder(string $businessId, bool $completed): \App\Models\RestaurantOrder
{
    $customer = \App\Models\Customer::create(['business_id' => $businessId, 'name' => 'Concurrent customer', 'phone' => '+923001'.random_int(1000000, 9999999)]);
    $order = \App\Models\RestaurantOrder::create(['business_id' => $businessId, 'customer_id' => $customer->id,
        'order_number' => 'D204C-'.Str::random(12), 'status' => $completed ? 'completed' : 'ready',
        'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '0', 'discount' => '0', 'total' => '100.00',
        'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'web', 'is_test' => false,
        'placed_at' => now()->subMinute(), 'completed_at' => $completed ? now()->subSecond() : null]);
    \App\Models\RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Meal', 'unit_price' => '100', 'quantity' => 1, 'line_total' => '100']);
    return $order;
}

function d204cSwitchPayload(array $fixture, string $model, ?string $versionId = null, bool $allowBlocked = false): array
{
    $preview = app(\App\Domain\Billing\BillingModelSwitchService::class)->preview(Business::findOrFail($fixture['business_id']), $model, $versionId);
    if (! $allowBlocked) d204cAssert($preview['financially_safe'], 'Switch preview blocked: '.implode(' ', $preview['blocking_reasons']));
    return ['business_id' => $fixture['business_id'], 'target_model' => $model, 'version_id' => $versionId,
        'reason' => 'Disposable PostgreSQL concurrency check', 'idempotency_key' => (string) Str::uuid(),
        'state_version' => $preview['state_version'], 'admin_id' => $fixture['admin_id']];
}

function d204cPair(string $firstOp, array $first, string $secondOp, array $second, string $name): array
{
    $dir = d204cControlDir();
    $a = d204cSpawn($firstOp, $first, $dir, $name.'-a');
    $b = d204cSpawn($secondOp, $second, $dir, $name.'-b');
    d204cRelease($dir);
    return [d204cCollect($a), d204cCollect($b)];
}

function d204cRunScenarios(): void
{
    $fixture = d204cPpoFixture('DUPLICATE');
    $payload = d204cSwitchPayload($fixture, 'monthly_subscription', $fixture['version_id']);
    [$a, $b] = d204cPair('switch_model', $payload, 'switch_model', $payload, 'duplicate');
    d204cAssert($a['ok'] && $b['ok'] && $a['result']['contract_id'] === $b['result']['contract_id'], 'Duplicate switch did not replay one result.');
    d204cAssert(BusinessBillingContract::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->count() === 2, 'Duplicate switch created extra contract.');
    d204cAssert(BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->where('statement_status', 'finalized')->count() === 1, 'Duplicate switch created extra statement.');
    d204cAssert(SubscriptionInvoice::where('business_id', $fixture['business_id'])->count() === 1, 'Duplicate switch created extra invoice.');
    d204cReport('1_duplicate_PPO_to_Monthly', ['contracts' => 2, 'statements' => 1, 'invoices' => 1]);

    $fixture = d204cPpoFixture('CONFLICT');
    $first = d204cSwitchPayload($fixture, 'monthly_subscription', $fixture['version_id']);
    $second = $first; $second['idempotency_key'] = (string) Str::uuid();
    [$a, $b] = d204cPair('switch_model', $first, 'switch_model', $second, 'conflict');
    d204cAssert((int) $a['ok'] + (int) $b['ok'] === 1, 'Conflicting confirmations did not elect one winner.');
    d204cAssert(BusinessBillingContract::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->count() === 2, 'Conflicting switch created extra coverage.');
    d204cReport('2_conflicting_switches', ['winner' => $a['ok'] ? 'A' : 'B']);

    $fixture = d204cPpoFixture('BILLING-WORKER');
    $order = d204cOrder($fixture['business_id'], true);
    $payload = d204cSwitchPayload($fixture, 'monthly_subscription', $fixture['version_id'], true);
    [$switch, $billing] = d204cPair('switch_model', $payload, 'bill_order', ['order_id' => $order->id], 'billing');
    d204cAssert($billing['ok'], 'Order billing worker failed: '.json_encode($billing));
    d204cAssert(! $switch['ok'], 'Unknown PPO amount was confirmed during a billing-worker race.');
    $fresh = d204cSwitchPayload($fixture, 'monthly_subscription', $fixture['version_id']);
    $switch = ['ok' => true, 'result' => d204cWork('switch_model', $fresh)];
    d204cAssert(\App\Models\OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count() === 1, 'Order fee was duplicated or omitted.');
    d204cAssert(\App\Models\BusinessBillingStatementItem::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count() === 1, 'Closed statement did not include earned fee exactly once.');
    d204cReport('3_switch_vs_PPO_billing_worker', ['billing_entries' => 1, 'statement_items' => 1]);

    $fixture = d204cPpoFixture('COMPLETION');
    $order = d204cOrder($fixture['business_id'], false);
    $payload = d204cSwitchPayload($fixture, 'monthly_subscription', $fixture['version_id']);
    [$switch, $complete] = d204cPair('switch_model', $payload, 'complete_order', ['order_id' => $order->id], 'completion');
    d204cAssert($complete['ok'], 'Order completion worker failed: '.json_encode($complete));
    // A concurrent completion can invalidate an advisory preview. Refresh once when
    // that happens; the final order must be covered by exactly one model.
    if (! $switch['ok']) {
        $completed = \App\Models\RestaurantOrder::findOrFail($order->id);
        $atCompletion = app(\App\Domain\Billing\BillingContractResolver::class)->resolveForBusinessAt($fixture['business_id'], CarbonImmutable::instance($completed->completed_at));
        if ($atCompletion?->billing_model === 'pay_per_order') d204cWork('bill_order', ['order_id' => $order->id]);
        $fresh = d204cSwitchPayload($fixture, 'monthly_subscription', $fixture['version_id']);
        $switch = ['ok' => true, 'result' => d204cWork('switch_model', $fresh)];
    }
    $entry = \App\Models\OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first();
    $contract = app(\App\Domain\Billing\BillingContractResolver::class)->resolveForBusinessAt($fixture['business_id'], CarbonImmutable::instance($order->fresh()->completed_at));
    d204cAssert($contract !== null, 'Completion has no billing coverage.');
    if ($contract->billing_model === 'pay_per_order') d204cAssert($entry !== null, 'Pre-cutoff completed PPO order lost its billing entry.');
    d204cAssert(SubscriptionInvoice::where('business_id', $fixture['business_id'])->count() === 1, 'Completion race duplicated Monthly invoice.');
    d204cReport('4_switch_vs_order_completion', ['completed_model' => $contract->billing_model]);

    $fixture = d204cFixture('RENEWAL');
    app(\App\Domain\CommercialBilling\CommercialPricingVersionService::class)->create($fixture['business_id'], [
        'rate_basis_points' => 1000, 'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
        'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => '2026-01-01 UTC']);
    $start = CarbonImmutable::now()->subMonth()->addDays(2);
    $sub = app(NoTrialSubscriptionInitializer::class)->initialize($fixture['business_id'], $fixture['version_id'], $start, $fixture['admin_id']);
    $invoice = SubscriptionInvoice::where('subscription_id', $sub->id)->sole();
    $payment = SubscriptionPayment::create(['business_id' => $fixture['business_id'], 'amount_minor' => $invoice->final_payable_minor,
        'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'status' => 'verified', 'submitted_at' => now(),
        'submitted_by_type' => 'user', 'submitted_by_id' => $fixture['admin_id'], 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => $fixture['admin_id']]);
    \App\Models\SubscriptionPaymentAllocation::create(['business_id' => $fixture['business_id'], 'subscription_payment_id' => $payment->id,
        'subscription_invoice_id' => $invoice->id, 'amount_minor' => $invoice->final_payable_minor]);
    $invoice->update(['settled_minor' => $invoice->final_payable_minor, 'outstanding_minor' => 0, 'collection_status' => 'paid']);
    $sub->update(['status' => 'active']);
    $payload = d204cSwitchPayload($fixture, 'pay_per_order');
    [$switch, $renewal] = d204cPair('switch_model', $payload, 'issue_renewal', ['subscription_id' => $sub->id, 'admin_id' => $fixture['admin_id']], 'renewal');
    d204cAssert((int) $switch['ok'] + (int) $renewal['ok'] === 1, 'Switch/renewal race did not choose one financially consistent outcome: '.json_encode([$switch, $renewal]));
    d204cAssert(SubscriptionInvoice::where('subscription_id', $sub->id)->count() === ($switch['ok'] ? 1 : 2), 'Renewal receivable count inconsistent with winning operation.');
    d204cReport('5_switch_vs_renewal', ['winner' => $switch['ok'] ? 'switch' : 'renewal']);

    $fixture = d204cPpoFixture('PAYMENT');
    $payload = d204cSwitchPayload($fixture, 'monthly_subscription', $fixture['version_id']);
    [$switch, $verification] = d204cPair('switch_model', $payload, 'verify_payment', ['business_id' => $fixture['business_id'], 'admin_id' => $fixture['admin_id']], 'payment');
    d204cAssert($switch['ok'] && $verification['ok'], 'Switch/payment race worker failed.');
    if (isset($verification['result']['unavailable'])) d204cWork('verify_payment', ['business_id' => $fixture['business_id'], 'admin_id' => $fixture['admin_id']]);
    d204cAssert(SubscriptionInvoice::where('business_id', $fixture['business_id'])->count() === 1, 'Payment race duplicated initial invoice.');
    d204cAssert(SubscriptionPayment::where('business_id', $fixture['business_id'])->where('status', 'verified')->count() === 1, 'Payment race failed to settle exactly once.');
    d204cReport('6_switch_vs_payment_verification', ['verified_payments' => 1]);

    $fixture = d204cPpoFixture('ROLLBACK');
    $payload = d204cSwitchPayload($fixture, 'monthly_subscription', $fixture['version_id']);
    try {
        DB::transaction(function () use ($payload): void { d204cWork('switch_model', $payload); throw new RuntimeException('D204C_INJECTED_ROLLBACK'); });
        d204cFail('Injected rollback did not throw.');
    } catch (RuntimeException $exception) { if ($exception->getMessage() !== 'D204C_INJECTED_ROLLBACK') throw $exception; }
    d204cAssert(BusinessBillingContract::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->count() === 1, 'Rollback left a switched contract.');
    d204cAssert(BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->count() === 0, 'Rollback left a closed statement.');
    d204cAssert(BusinessSubscription::where('business_id', $fixture['business_id'])->count() === 0, 'Rollback left a subscription.');
    d204cReport('7_atomic_rollback', ['contracts' => 1, 'statements' => 0, 'subscriptions' => 0]);

    $fixture = d204cPaidMonthlyFixture('REVERSAL');
    $switchPayload = d204cSwitchPayload($fixture, 'pay_per_order');
    d204cWork('switch_model', $switchPayload);
    [$a, $b] = d204cPair('reverse_payment', ['payment_id' => $fixture['payment_id'], 'admin_id' => $fixture['admin_id']],
        'reverse_payment', ['payment_id' => $fixture['payment_id'], 'admin_id' => $fixture['admin_id']], 'duplicate-reversal');
    d204cAssert($a['ok'] && $b['ok'], 'Duplicate reversal workers failed: '.json_encode([$a, $b]));
    d204cAssert(BusinessBillingContract::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->count() === 1, 'Reversal left a future PPO contract.');
    d204cAssert(! BusinessSubscription::findOrFail($fixture['subscription_id'])->cancel_at_period_end, 'Reversal left Monthly cancellation scheduled.');
    d204cAssert(SubscriptionInvoice::findOrFail($fixture['invoice_id'])->outstanding_minor == $fixture['amount_minor'], 'Reversal did not reopen the full receivable.');
    d204cAssert(\App\Models\SubscriptionPaymentAllocation::where('subscription_payment_id', $fixture['payment_id'])->count() === 1, 'Reversal lost historical allocation.');
    d204cAssert(\App\Models\CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->where('action', 'billing_model_switch_cancelled')->count() === 1, 'Duplicate reversal wrote duplicate switch audit.');
    d204cReport('8_reversal_before_boundary_and_duplicate_execution');

    $fixture = d204cPaidMonthlyFixture('RACE');
    [$switch, $reversal] = d204cPair('switch_model', d204cSwitchPayload($fixture, 'pay_per_order'),
        'reverse_payment', ['payment_id' => $fixture['payment_id'], 'admin_id' => $fixture['admin_id']], 'switch-reversal');
    d204cAssert($reversal['ok'], 'Concurrent reversal failed: '.json_encode($reversal));
    d204cAssert(BusinessBillingContract::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->count() === 1, 'Concurrent reversal left future PPO coverage.');
    d204cAssert(! BusinessSubscription::findOrFail($fixture['subscription_id'])->cancel_at_period_end, 'Concurrent reversal left cancellation.');
    d204cAssert(SubscriptionInvoice::findOrFail($fixture['invoice_id'])->outstanding_minor == $fixture['amount_minor'], 'Concurrent reversal left a false paid invoice.');
    d204cReport('9_simultaneous_switch_and_reversal', ['switch_committed_before_reversal' => $switch['ok']]);

    $fixture = d204cPaidMonthlyFixture('REVERSAL-ROLLBACK');
    d204cWork('switch_model', d204cSwitchPayload($fixture, 'pay_per_order'));
    try {
        DB::transaction(function () use ($fixture): void {
            d204cWork('reverse_payment', ['payment_id' => $fixture['payment_id'], 'admin_id' => $fixture['admin_id']]);
            throw new RuntimeException('D204C_REVERSAL_ROLLBACK');
        });
        d204cFail('Reversal rollback did not throw.');
    } catch (RuntimeException $exception) { if ($exception->getMessage() !== 'D204C_REVERSAL_ROLLBACK') throw $exception; }
    d204cAssert(SubscriptionPayment::findOrFail($fixture['payment_id'])->status === 'verified', 'Rollback persisted reversed payment.');
    d204cAssert(BusinessBillingContract::withoutGlobalScopes()->where('business_id', $fixture['business_id'])->count() === 2, 'Rollback removed scheduled contract.');
    d204cAssert(BusinessSubscription::findOrFail($fixture['subscription_id'])->cancel_at_period_end, 'Rollback removed scheduled cancellation.');
    d204cReport('10_reversal_transaction_rollback');
}

function d204cPaidMonthlyFixture(string $name): array
{
    $fixture = d204cFixture($name);
    app(\App\Domain\CommercialBilling\CommercialPricingVersionService::class)->create($fixture['business_id'], [
        'rate_basis_points' => 1000, 'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
        'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => '2026-01-01 UTC']);
    $sub = app(NoTrialSubscriptionInitializer::class)->initialize($fixture['business_id'], $fixture['version_id'], CarbonImmutable::now()->subDay(), $fixture['admin_id']);
    $invoice = SubscriptionInvoice::where('subscription_id', $sub->id)->sole();
    $payment = SubscriptionPayment::create(['business_id' => $fixture['business_id'], 'amount_minor' => $invoice->final_payable_minor,
        'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'status' => 'verified', 'submitted_at' => now(),
        'submitted_by_type' => 'user', 'submitted_by_id' => $fixture['admin_id'], 'verified_at' => now(),
        'verified_by_type' => 'user', 'verified_by_id' => $fixture['admin_id']]);
    \App\Models\SubscriptionPaymentAllocation::create(['business_id' => $fixture['business_id'], 'subscription_payment_id' => $payment->id,
        'subscription_invoice_id' => $invoice->id, 'amount_minor' => $invoice->final_payable_minor]);
    $invoice->update(['settled_minor' => $invoice->final_payable_minor, 'outstanding_minor' => 0, 'collection_status' => 'paid']);
    $sub->update(['status' => 'active']);
    return $fixture + ['subscription_id' => $sub->id, 'invoice_id' => $invoice->id, 'payment_id' => $payment->id, 'amount_minor' => (int) $invoice->final_payable_minor];
}

if ($mode === 'run') {
    d204cRunScenarios();
    echo "D204C_APPLICATION_CONCURRENCY_PASS\n";
    exit(0);
}
if ($mode === 'hold-run') {
    d205RunOperationalHoldScenarios();
    echo "D205_OPERATIONAL_HOLD_CONCURRENCY_PASS\n";
    exit(0);
}
d204cFail('Unknown mode.');

function d205RunOperationalHoldScenarios(): void
{
    $fixture = d204cPpoFixture('D205-HOLD');
    $otherFixture = d204cPpoFixture('D205-HOLD-OTHER');
    $business = Business::findOrFail($fixture['business_id']);
    $service = app(BusinessOperationalHoldService::class);
    $preview = $service->preview($business, true);
    $apply = ['business_id' => $business->id, 'hold' => true, 'reason' => 'D205 concurrency validation',
        'idempotency_key' => (string) Str::uuid(), 'state_version' => $preview['state_version'], 'admin_id' => $fixture['admin_id']];
    [$first, $duplicate] = d204cPair('operational_hold', $apply, 'operational_hold', $apply, 'd205-hold-duplicate');
    d204cAssert($first['ok'] && $duplicate['ok'] && ($first['result']['held'] ?? false) && ($duplicate['result']['held'] ?? false), 'Concurrent duplicate hold confirmation failed: '.json_encode([$first, $duplicate]));
    d204cAssert(SubscriptionAuditRecord::where('business_id', $business->id)->where('event_type', 'operational_hold_applied')->count() === 1, 'Duplicate hold produced more than one audit event.');
    d204cAssert(($business->fresh()->metadata['operational_hold'] ?? null) === 'financial', 'Concurrent hold was not persisted.');
    d204cAssert(! app(BusinessServiceAccessPolicy::class)->decide($business->fresh(), BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER)['allowed'], 'Operational hold did not restrict PPO order access.');
    d204cReport('D205_1_duplicate_hold_confirmation', ['audit_events' => 1, 'held' => true]);

    $releasePreview = $service->preview($business->fresh(), false);
    $releaseA = ['business_id' => $business->id, 'hold' => false, 'reason' => 'D205 release race A',
        'idempotency_key' => (string) Str::uuid(), 'state_version' => $releasePreview['state_version'], 'admin_id' => $fixture['admin_id']];
    $releaseB = $releaseA; $releaseB['reason'] = 'D205 release race B'; $releaseB['idempotency_key'] = (string) Str::uuid();
    [$a, $b] = d204cPair('operational_hold', $releaseA, 'operational_hold', $releaseB, 'd205-hold-release');
    d204cAssert((int) $a['ok'] + (int) $b['ok'] === 1, 'Concurrent stale release confirmations did not serialize to one winner: '.json_encode([$a, $b]));
    d204cAssert(($business->fresh()->metadata['operational_hold'] ?? null) === null, 'Successful release left the operational hold in place.');
    d204cAssert(SubscriptionAuditRecord::where('business_id', $business->id)->whereIn('event_type', ['operational_hold_applied', 'operational_hold_released'])->count() === 2, 'Hold release audit history is missing or duplicated.');
    d204cReport('D205_2_concurrent_stale_release', ['successful_confirmations' => 1, 'audit_events' => 2]);

    $business->update(['is_active' => false]);
    $suspendedPreview = $service->preview($business->fresh(), true);
    $service->confirm($business->fresh(), true, 'D205 security check', (string) Str::uuid(), $suspendedPreview['state_version'], $fixture['admin_id']);
    $release = $service->preview($business->fresh(), false);
    $released = $service->confirm($business->fresh(), false, 'D205 release while suspended', (string) Str::uuid(), $release['state_version'], $fixture['admin_id']);
    d204cAssert(! $released['access']['allowed'] && $released['access']['reason_code'] === 'BUSINESS_SUSPENDED', 'Releasing a hold bypassed global security suspension.');
    d204cAssert(! app(BusinessServiceAccessPolicy::class)->decide($business->fresh(), BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION)['allowed'], 'Security suspension did not block AI after hold release.');
    d204cReport('D205_3_security_suspension_survives_resume', ['access' => $released['access']['reason_code']]);

    $monthly = d204cPaidMonthlyFixture('D205-MONTHLY-HOLD-PAYMENT-RACE');
    $monthlyBusiness = Business::findOrFail($monthly['business_id']);
    $monthlyPreview = $service->preview($monthlyBusiness, true);
    $service->confirm($monthlyBusiness, true, 'D205 monthly operational hold', (string) Str::uuid(), $monthlyPreview['state_version'], $monthly['admin_id']);
    $releasePreview = $service->preview($monthlyBusiness->fresh(), false);
    $release = ['business_id' => $monthlyBusiness->id, 'hold' => false, 'reason' => 'D205 release concurrent with payment reversal',
        'idempotency_key' => (string) Str::uuid(), 'state_version' => $releasePreview['state_version'], 'admin_id' => $monthly['admin_id']];
    [$releaseResult, $reversalResult] = d204cPair('operational_hold', $release,
        'reverse_payment', ['payment_id' => $monthly['payment_id'], 'admin_id' => $monthly['admin_id']], 'd205-hold-payment-reversal');
    d204cAssert($releaseResult['ok'] && $reversalResult['ok'], 'Concurrent Monthly hold release/payment reversal failed: '.json_encode([$releaseResult, $reversalResult]));
    d204cAssert(($monthlyBusiness->fresh()->metadata['operational_hold'] ?? null) === null, 'Monthly operational hold did not release.');
    d204cAssert(SubscriptionPayment::findOrFail($monthly['payment_id'])->status === SubscriptionPayment::STATUS_REVERSED, 'Monthly payment reversal was not persisted.');
    $monthlyAccess = app(BusinessServiceAccessPolicy::class)->decide($monthlyBusiness->fresh(), BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
    d204cAssert(! $monthlyAccess['allowed'] && $monthlyAccess['reason_code'] === 'MONTHLY_PAYMENT_REQUIRED', 'Releasing operational hold bypassed reversed Monthly payment restriction: '.json_encode($monthlyAccess));
    d204cReport('D205_5_hold_release_vs_monthly_payment_reversal', ['access' => $monthlyAccess['reason_code']]);

    $monthly = d204cPaidMonthlyFixture('D205-PAYMENT-ACCESS-RACE');
    [$reversalResult, $accessDuringRace] = d204cPair('reverse_payment', ['payment_id' => $monthly['payment_id'], 'admin_id' => $monthly['admin_id']],
        'decide_access', ['business_id' => $monthly['business_id']], 'd205-payment-access');
    d204cAssert($reversalResult['ok'], 'Payment reversal racing access evaluation failed: '.json_encode($reversalResult));
    $accessAfterReversal = app(BusinessServiceAccessPolicy::class)->decide(Business::findOrFail($monthly['business_id']), BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
    d204cAssert(! $accessAfterReversal['allowed'] && $accessAfterReversal['reason_code'] === 'MONTHLY_PAYMENT_REQUIRED', 'Access remained allowed after payment reversal: '.json_encode([$accessDuringRace, $accessAfterReversal]));
    d204cReport('D205_6_payment_reversal_vs_access_decision', ['concurrent_decision' => $accessDuringRace['result']['reason_code'] ?? null, 'final_access' => $accessAfterReversal['reason_code']]);

    $business->update(['is_active' => true, 'metadata' => []]);
    $rollbackPreview = $service->preview($business->fresh(), true);
    $rollback = ['business_id' => $business->id, 'hold' => true, 'reason' => 'D205 injected rollback',
        'idempotency_key' => (string) Str::uuid(), 'state_version' => $rollbackPreview['state_version'], 'admin_id' => $fixture['admin_id']];
    try {
        DB::transaction(function () use ($service, $business, $rollback): void {
            $service->confirm($business->fresh(), true, $rollback['reason'], $rollback['idempotency_key'], $rollback['state_version'], $rollback['admin_id']);
            throw new RuntimeException('D205_INJECTED_HOLD_ROLLBACK');
        });
        d204cFail('Operational hold rollback did not throw.');
    } catch (RuntimeException $exception) { if ($exception->getMessage() !== 'D205_INJECTED_HOLD_ROLLBACK') throw $exception; }
    d204cAssert(($business->fresh()->metadata['operational_hold'] ?? null) === null, 'Rolled-back hold persisted metadata.');
    d204cAssert(SubscriptionAuditRecord::where('business_id', $business->id)->where('event_type', 'operational_hold_applied')->count() === 2, 'Rolled-back hold persisted its audit record.');
    d204cAssert(Business::whereKey($fixture['business_id'])->exists() && (Business::findOrFail($otherFixture['business_id'])->metadata['operational_hold'] ?? null) === null, 'Hold test affected a different business.');
    d204cReport('D205_4_hold_rollback_and_tenant_isolation', ['rolled_back' => true]);
}
