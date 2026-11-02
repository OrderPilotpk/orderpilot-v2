<?php

// Run only against an explicitly provisioned local PostgreSQL disposable database:
// D204B_DISPOSABLE_PG=1, DB_URL empty, D204B_IDENTITY_FILE and DB_* set for this run.
// Every parent and spawned PHP worker repeats the connection identity checks.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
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

if (getenv('D204B_NEGATIVE_CONFIG_URL') === '1') {
    config()->set('database.connections.pgsql.url', 'postgresql://synthetic.invalid/no-database');
}

function d204bFail(string $message): never { throw new RuntimeException($message); }
function d204bAssert(bool $condition, string $message): void { if (! $condition) d204bFail($message); }

function d204bSafeDatabase(): void
{
    $root = realpath(dirname(__DIR__, 2));
    $markerPath = (string) getenv('D204B_IDENTITY_FILE');
    $markerRealPath = $markerPath !== '' ? realpath($markerPath) : false;
    if (! $root || ! $markerRealPath || dirname($markerRealPath) !== $root
        || ! preg_match('/^\.tmp-d204b-identity-[a-f0-9]{32}\.json$/D', basename($markerRealPath))) {
        d204bFail('D204B safety: local run-specific identity file is required.');
    }
    $marker = json_decode((string) file_get_contents($markerRealPath), true);
    if (! is_array($marker) || ! preg_match('/^[a-f0-9]{32}$/D', (string) ($marker['run_id'] ?? ''))
        || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['nonce'] ?? ''))
        || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['container_id'] ?? ''))
        || ! preg_match('/^sha256:[a-f0-9]{64}$/D', (string) ($marker['image_id'] ?? ''))
        || ! filter_var($marker['server_address'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        || ! ctype_digit((string) ($marker['host_port'] ?? ''))
        || (int) $marker['host_port'] < 1 || (int) $marker['host_port'] > 65535) {
        d204bFail('D204B safety: identity marker is malformed.');
    }
    $database = 'orderpilot_d204b_'.$marker['run_id'].'_test';
    $role = 'd204b_test_role';
    $pgsql = config('database.connections.pgsql');
    if (getenv('D204B_DISPOSABLE_PG') !== '1' || getenv('APP_ENV') !== 'testing'
        || app()->configurationIsCached() || file_exists(dirname(__DIR__, 2).'/bootstrap/cache/config.php')) {
        d204bFail('D204B safety: explicit opt-in, testing environment and uncached Laravel configuration are required.');
    }
    if (trim((string) getenv('DB_URL')) !== '' || trim((string) env('DB_URL')) !== '' || trim((string) ($pgsql['url'] ?? '')) !== '') {
        d204bFail('D204B safety: DB_URL is forbidden.');
    }
    if (getenv('DB_CONNECTION') !== 'pgsql' || config('database.default') !== 'pgsql'
        || ($pgsql['driver'] ?? null) !== 'pgsql' || getenv('DB_HOST') !== '127.0.0.1'
        || ($pgsql['host'] ?? null) !== '127.0.0.1' || getenv('DB_PORT') !== (string) $marker['host_port']
        || (string) ($pgsql['port'] ?? '') !== (string) $marker['host_port']
        || getenv('DB_DATABASE') !== $database || ($pgsql['database'] ?? null) !== $database
        || getenv('DB_USERNAME') !== $role || ($pgsql['username'] ?? null) !== $role
        || trim((string) getenv('DB_PASSWORD')) !== '') {
        d204bFail('D204B safety: effective Laravel configuration is not the approved local test connection.');
    }
    if (($marker['database'] ?? null) !== $database || ($marker['role'] ?? null) !== $role
        || getenv('D204B_TEST_CONTAINER_ID') !== $marker['container_id']
        || getenv('D204B_TEST_IMAGE_ID') !== $marker['image_id']
        || getenv('D204B_TEST_SERVER_ADDRESS') !== $marker['server_address']
        || getenv('D204B_TEST_HOST_PORT') !== $marker['host_port']) {
        d204bFail('D204B safety: run-specific container and database identity do not match.');
    }
    $connection = DB::connection('pgsql');
    $effective = $connection->getConfig();
    if (trim((string) ($effective['url'] ?? '')) !== '' || ($effective['host'] ?? null) !== '127.0.0.1'
        || (string) ($effective['port'] ?? '') !== (string) $marker['host_port']
        || ($effective['database'] ?? null) !== $database || ($effective['username'] ?? null) !== $role) {
        d204bFail('D204B safety: resolved PostgreSQL connection differs from the approved settings.');
    }
    $actual = $connection->selectOne('SELECT current_database() AS database_name, current_user AS role_name, host(inet_server_addr()) AS server_address, inet_server_port() AS server_port, current_setting(\'transaction_isolation\') AS isolation');
    $identity = $connection->selectOne('SELECT system_identifier FROM pg_control_system()');
    $provisioned = $connection->selectOne('SELECT run_id, nonce, system_identifier, container_id, image_id, host_port, server_address FROM d204b_test_identity');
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
        d204bFail('D204B safety: actual PostgreSQL server, role, isolation or run marker does not match.');
    }
}

try {
    d204bSafeDatabase();
} catch (Throwable $exception) {
    $message = str_starts_with($exception->getMessage(), 'D204B safety:')
        ? $exception->getMessage()
        : 'D204B safety: database identity verification failed ('.get_class($exception).').';
    fwrite(STDERR, 'D204B_REFUSED: '.$message.PHP_EOL);
    exit(1);
}

// Bound every database operation on the verified disposable connection, including workers.
DB::connection('pgsql')->statement("SET lock_timeout = '5s'");
DB::connection('pgsql')->statement("SET statement_timeout = '20s'");
Carbon::setTestNow(CarbonImmutable::parse('2026-03-02 10:00:00 UTC'));
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-02 10:00:00 UTC'));

$mode = $argv[1] ?? '';
if ($mode === 'guard') { echo "D204B_DISPOSABLE_IDENTITY_VERIFIED\n"; exit(0); }
if ($mode === 'migrate') {
    $exit = Artisan::call('migrate', ['--force' => true]);
    echo Artisan::output();
    exit($exit);
}

function d204bFixture(string $prefix, int $price = 500000): array
{
    $business = Business::create([
        'name' => "D204B {$prefix}",
        'slug' => 'd204b-'.Str::lower(Str::random(12)),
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

function d204bWork(string $op, array $payload): array
{
    if ($op === 'initialize_retry') {
        try {
            DB::transaction(function () use ($payload): void {
                app(NoTrialSubscriptionInitializer::class)->initialize($payload['business_id'], $payload['version_id'], CarbonImmutable::parse($payload['effective_at']), $payload['admin_id']);
                throw new RuntimeException('D204B_INJECTED_TRANSACTION_ROLLBACK');
            });
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'D204B_INJECTED_TRANSACTION_ROLLBACK') throw $exception;
        }
        return d204bWork('initialize', $payload);
    }
    if ($op === 'initialize_rollback') {
        DB::beginTransaction();
        try {
            app(NoTrialSubscriptionInitializer::class)->initialize($payload['business_id'], $payload['version_id'], CarbonImmutable::parse($payload['effective_at']), $payload['admin_id']);
            file_put_contents($payload['control'].'/transaction-open', 'ready');
            $deadline = microtime(true) + 10;
            while (! file_exists($payload['control'].'/release-rollback') && microtime(true) < $deadline) usleep(20000);
            if (! file_exists($payload['control'].'/release-rollback')) d204bFail('Rollback barrier timed out.');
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
        ];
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

    d204bFail('Unknown worker operation: '.$op);
}

if ($mode === 'worker') {
    $op = $argv[2] ?? '';
    $payload = json_decode(base64_decode($argv[3] ?? '', true) ?: '', true);
    $control = $argv[4] ?? '';
    $slot = $argv[5] ?? 'worker';
    if (! is_array($payload) || ! is_dir($control)) d204bFail('Worker payload/control directory invalid.');
    file_put_contents($control.'/ready-'.$slot, 'ready');
    for ($i = 0; $i < 200 && ! file_exists($control.'/go'); $i++) usleep(50000);
    if (! file_exists($control.'/go')) d204bFail('Worker launch barrier timed out.');
    try { echo json_encode(['ok' => true, 'result' => d204bWork($op, $payload)], JSON_UNESCAPED_SLASHES).PHP_EOL; }
    catch (Throwable $exception) { echo json_encode(['ok' => false, 'error' => $exception->getMessage(), 'code' => $exception->getCode()], JSON_UNESCAPED_SLASHES).PHP_EOL; }
    exit(0);
}

function d204bControlDir(): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'d204b-'.Str::random(16);
    if (! mkdir($dir)) d204bFail('Could not create worker control directory.');
    return $dir;
}

$GLOBALS['d204b_active_workers'] = [];
register_shutdown_function(function (): void {
    foreach ($GLOBALS['d204b_active_workers'] as $worker) {
        if (is_resource($worker['process'])) proc_terminate($worker['process']);
        foreach ($worker['pipes'] as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($worker['process'])) proc_close($worker['process']);
    }
    $GLOBALS['d204b_active_workers'] = [];
});

function d204bRelease(string $dir): void { file_put_contents($dir.'/go', 'go'); }

function d204bSpawn(string $op, array $payload, string $dir, string $slot): array
{
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' worker '.escapeshellarg($op).' '.escapeshellarg(base64_encode(json_encode($payload))).' '.escapeshellarg($dir).' '.escapeshellarg($slot);
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) d204bFail('Could not start a separate PostgreSQL application worker.');
    $deadline = microtime(true) + 10;
    while (! file_exists($dir.'/ready-'.$slot) && microtime(true) < $deadline) usleep(20000);
    if (! file_exists($dir.'/ready-'.$slot)) {
        proc_terminate($process);
        foreach ($pipes as $pipe) fclose($pipe);
        proc_close($process);
        d204bFail('Application worker did not become ready.');
    }
    $worker = ['process' => $process, 'pipes' => $pipes, 'slot' => $slot, 'dir' => $dir, 'op' => $op];
    $GLOBALS['d204b_active_workers'][$slot] = $worker;
    return $worker;
}

function d204bCollect(array $worker): array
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
    unset($GLOBALS['d204b_active_workers'][$worker['slot']]);
    $exit = $status['exitcode'] >= 0 ? $status['exitcode'] : $closed;
    @unlink($worker['dir'].'/ready-'.$worker['slot']);
    // Keep the shared release barrier until every spawned worker has passed it.
    if (count(glob($worker['dir'].'/ready-*')) === 0) {
        @unlink($worker['dir'].'/go');
        @rmdir($worker['dir']);
    }
    if ($status['running']) d204bFail('Application worker exceeded 30-second deadline for '.$worker['op'].': '.trim($stderr));
    $result = json_decode(trim($stdout), true);
    if (! is_array($result)) d204bFail('Worker returned invalid output for '.$worker['op'].': '.trim($stderr).' '.trim($stdout));
    $result['exit_code'] = $exit;
    if ($stderr !== '') $result['stderr'] = trim($stderr);
    if ($exit !== 0) d204bFail('Application worker exited unsuccessfully for '.$worker['op'].': '.trim($stderr));
    return $result;
}

function d204bReport(string $name, array $details = []): void
{
    echo $name.' PASS '.json_encode($details, JSON_UNESCAPED_SLASHES).PHP_EOL;
}

function d204bRunScenarios(): void
{
    echo "SCENARIO_1_START\n";
    // Scenario 1: Two concurrent workers call initialize() on same business simultaneously with identical params.
    $f1 = d204bFixture('RACE1');
    $effectiveAt = '2026-03-01 10:00:00 UTC';
    $payload1 = [
        'business_id' => $f1['business_id'],
        'version_id' => $f1['version_id'],
        'effective_at' => $effectiveAt,
        'admin_id' => $f1['admin_id'],
    ];
    $dir = d204bControlDir();
    $w1 = d204bSpawn('initialize', $payload1, $dir, 'race1-1');
    $w2 = d204bSpawn('initialize', $payload1, $dir, 'race1-2');
    d204bRelease($dir);
    $r1 = d204bCollect($w1);
    $r2 = d204bCollect($w2);
    d204bAssert(($r1['ok'] ?? false) && ($r2['ok'] ?? false), 'Scenario 1 concurrent initialization failed.');
    $subCount = BusinessSubscription::where('business_id', $f1['business_id'])->count();
    $invCount = SubscriptionInvoice::where('business_id', $f1['business_id'])->count();
    d204bAssert($subCount === 1, "Expected exactly 1 subscription, found {$subCount}.");
    d204bAssert($invCount === 1, "Expected exactly 1 invoice, found {$invCount}.");
    d204bAssert($r1['result']['subscription_id'] === $r2['result']['subscription_id'], 'Workers returned different subscription IDs.');
    $initialInvoice = SubscriptionInvoice::where('business_id', $f1['business_id'])->sole();
    d204bAssert((int) $initialInvoice->final_payable_minor === 500000 && $initialInvoice->plan_version_id === $f1['version_id'], 'Initial invoice snapshot or amount changed in duplicate race.');
    d204bReport('1_concurrent_identical_initialization', ['subscriptions' => 1, 'invoices' => 1, 'sub_id' => $r1['result']['subscription_id']]);

    // Scenario 2: Verification must either see the committed initial invoice or report
    // it unavailable. It may never invent a payment against an absent invoice.
    echo "SCENARIO_2_START\n";
    $f2 = d204bFixture('INIT-PAY');
    $payload2 = ['business_id' => $f2['business_id'], 'version_id' => $f2['version_id'], 'effective_at' => $effectiveAt, 'admin_id' => $f2['admin_id']];
    $dir = d204bControlDir();
    $wInit = d204bSpawn('initialize', $payload2, $dir, 'init-pay-init');
    $wPay = d204bSpawn('verify_payment', ['business_id' => $f2['business_id'], 'admin_id' => $f2['admin_id']], $dir, 'init-pay-pay');
    d204bRelease($dir);
    $initResult = d204bCollect($wInit);
    $payResult = d204bCollect($wPay);
    d204bAssert(($initResult['ok'] ?? false) && ($payResult['ok'] ?? false), 'Initialization/payment race worker failed.');
    d204bAssert(BusinessSubscription::where('business_id', $f2['business_id'])->count() === 1, 'Initialization/payment race duplicated subscription.');
    d204bAssert(SubscriptionInvoice::where('business_id', $f2['business_id'])->count() === 1, 'Initialization/payment race duplicated invoice.');
    $initialPayOutcome = $payResult['result']['unavailable'] ?? 'verified';
    if (isset($payResult['result']['unavailable'])) {
        d204bAssert(SubscriptionPayment::where('business_id', $f2['business_id'])->count() === 0, 'Payment was created before invoice existed.');
        $payResult = ['ok' => true, 'result' => d204bWork('verify_payment', ['business_id' => $f2['business_id'], 'admin_id' => $f2['admin_id']])];
    }
    d204bAssert(SubscriptionPayment::where('business_id', $f2['business_id'])->count() === 1, 'Payment retry did not create exactly one payment.');
    d204bReport('2_initialization_vs_payment_verification', ['initial_outcome' => $initialPayOutcome, 'payments' => 1]);

    // Scenario 4: Two concurrent workers call initialize() with conflicting plan versions.
    echo "SCENARIO_4_START\n";
    $f2 = d204bFixture('RACE2');
    $plan2 = Plan::create([
        'id' => 'plan-'.Str::lower(Str::random(10)),
        'name' => 'Plan Competing',
        'slug' => 'plan-'.Str::lower(Str::random(10)),
        'price_monthly' => 0,
        'currency' => 'PKR',
        'max_staff_users' => 10,
        'features' => ['online_ordering'],
        'is_public' => true,
        'is_active' => true,
    ]);
    $version2 = app(SubscriptionPlanVersionService::class)->create(
        $plan2->id,
        ['price_minor' => 800000, 'currency' => 'PKR', 'staff_limit' => 10, 'features_snapshot' => ['online_ordering']],
        CarbonImmutable::parse('2026-01-01 UTC'),
        'v1-competing'
    );
    $payload2A = ['business_id' => $f2['business_id'], 'version_id' => $f2['version_id'], 'effective_at' => $effectiveAt, 'admin_id' => $f2['admin_id']];
    $payload2B = ['business_id' => $f2['business_id'], 'version_id' => $version2->id, 'effective_at' => $effectiveAt, 'admin_id' => $f2['admin_id']];
    $dir = d204bControlDir();
    $w1 = d204bSpawn('initialize', $payload2A, $dir, 'race2-1');
    $w2 = d204bSpawn('initialize', $payload2B, $dir, 'race2-2');
    d204bRelease($dir);
    $r1 = d204bCollect($w1);
    $r2 = d204bCollect($w2);
    $successCount = (($r1['ok'] ?? false) ? 1 : 0) + (($r2['ok'] ?? false) ? 1 : 0);
    d204bAssert($successCount === 1, "Expected exactly 1 winner in conflicting initialization, got {$successCount}.");
    $subCount2 = BusinessSubscription::where('business_id', $f2['business_id'])->count();
    d204bAssert($subCount2 === 1, "Expected exactly 1 subscription in DB for conflict race, found {$subCount2}.");
    d204bAssert(SubscriptionInvoice::where('business_id', $f2['business_id'])->count() === 1, 'Conflicting initialization duplicated invoice.');
    d204bReport('4_concurrent_conflicting_initialization', ['winner' => ($r1['ok'] ? 'A' : 'B'), 'total_subscriptions' => 1]);

    // Scenario 3: Initializer creates awaiting_payment subscription; worker verifies payment while worker checks access.
    echo "SCENARIO_3_START\n";
    $f3 = d204bFixture('RACE3');
    $sub3 = app(NoTrialSubscriptionInitializer::class)->initialize($f3['business_id'], $f3['version_id'], CarbonImmutable::parse($effectiveAt), $f3['admin_id']);
    // Before verification, access must be denied
    $policy = app(BusinessServiceAccessPolicy::class);
    $business3 = Business::findOrFail($f3['business_id']);
    $preDecision = $policy->decide($business3, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
    d204bAssert(! $preDecision['allowed'] && $preDecision['reason_code'] === 'MONTHLY_PAYMENT_REQUIRED', 'Access was allowed before payment verification.');

    // Race separate verification and lifecycle workers on physical connections.
    $dir = d204bControlDir();
    $wVerify = d204bSpawn('verify_payment', ['subscription_id' => $sub3->id, 'admin_id' => $f3['admin_id'], 'skip_lifecycle' => true], $dir, 'race3-verify');
    $wLifecycle = d204bSpawn('lifecycle', ['subscription_id' => $sub3->id, 'admin_id' => $f3['admin_id']], $dir, 'race3-lifecycle');
    d204bRelease($dir);
    $rVerify = d204bCollect($wVerify);
    $rLifecycle = d204bCollect($wLifecycle);
    d204bAssert(($rVerify['ok'] ?? false), 'Payment verification worker failed: '.($rVerify['error'] ?? ''));
    d204bAssert(($rLifecycle['ok'] ?? false), 'Lifecycle worker failed: '.($rLifecycle['error'] ?? ''));
    app(SubscriptionLifecycleService::class)->evaluate($sub3->id, CarbonImmutable::now(), $f3['admin_id']);
    d204bAssert($sub3->fresh()->status === BusinessSubscription::STATUS_ACTIVE, 'Verified invoice did not activate subscription.');
    d204bAssert(SubscriptionInvoice::where('subscription_id', $sub3->id)->count() === 1, 'Lifecycle race duplicated initial invoice.');
    d204bAssert(SubscriptionAuditRecord::where('business_id', $f3['business_id'])->where('event_type', 'subscription_activated')->count() === 1, 'Lifecycle race duplicated activation audit.');

    // After verification, access must be allowed
    $postDecision = $policy->decide($business3, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
    d204bAssert($postDecision['allowed'], 'Access was denied after payment verification.');
    d204bReport('3_payment_verification_vs_lifecycle', ['status' => $sub3->fresh()->status, 'allowed' => true]);

    // Scenario 5: Access evaluation may observe the state before or after reversal,
    // but the final persisted state must revoke the verified paid coverage.
    echo "SCENARIO_5_START\n";
    $dir = d204bControlDir();
    $wReverse = d204bSpawn('reverse_payment', ['payment_id' => $rVerify['result']['payment_id'], 'admin_id' => $f3['admin_id']], $dir, 'reverse');
    $wAccess = d204bSpawn('decide_access', ['business_id' => $f3['business_id']], $dir, 'access');
    d204bRelease($dir);
    $rReverse = d204bCollect($wReverse);
    $rAccess = d204bCollect($wAccess);
    d204bAssert(($rReverse['ok'] ?? false) && ($rAccess['ok'] ?? false), 'Reversal/access race worker failed.');
    $finalAccess = $policy->decide($business3->fresh(), BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
    d204bAssert(! $finalAccess['allowed'], 'Reversed payment retained operational access.');
    d204bAssert((int) SubscriptionInvoice::where('subscription_id', $sub3->id)->sole()->outstanding_minor === 500000, 'Reversal failed to restore invoice receivable.');
    d204bAssert(SubscriptionPayment::where('business_id', $f3['business_id'])->count() === 1, 'Reversal duplicated payment.');
    d204bAssert(\App\Models\SubscriptionPaymentAllocation::where('subscription_payment_id', $rVerify['result']['payment_id'])->count() === 1, 'Reversal erased or duplicated historical allocation.');
    d204bReport('5_reversal_vs_access_evaluation', ['during_race_allowed' => $rAccess['result']['allowed'], 'final_allowed' => false]);

    // Scenario 6: Historical PPO reconciliation races with Monthly initialization.
    echo "SCENARIO_6_START\n";
    $f4 = d204bFixture('PPO-ISO');
    $oldContract = BusinessBillingContract::where('business_id', $f4['business_id'])->sole();
    // Reconciliation requires PPO to be the current model. Keep Monthly future
    // effective while reconciling a completed historical PPO week segment.
    $oldContract->update(['effective_from' => CarbonImmutable::parse('2026-03-03 00:00:00 UTC')]);
    $ppoContract = BusinessBillingContract::create([
        'business_id' => $f4['business_id'],
        'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
        'effective_from' => CarbonImmutable::parse('2026-01-01 00:00:00 UTC'),
        'effective_until' => CarbonImmutable::parse('2026-03-03 00:00:00 UTC'),
        'contract_status' => 'completed',
        'reason' => 'Historical PPO',
    ]);
    $ppoStmt = BusinessBillingStatement::create([
        'business_id' => $f4['business_id'],
        'statement_number' => 'STMT-HIST-PG',
        'period_start' => CarbonImmutable::parse('2026-01-01 00:00:00 UTC'),
        'period_end' => CarbonImmutable::parse('2026-02-01 00:00:00 UTC'),
        'currency' => 'PKR',
        'statement_status' => 'finalized',
        'gross_orders_count' => 5,
        'eligible_orders_count' => 5,
        'eligible_sales_minor' => 500000,
        'gross_fee_minor' => 25000,
        'adjustment_minor' => 0,
        'final_payable_minor' => 25000,
        'settled_minor' => 10000,
        'outstanding_minor' => 15000,
        'collection_status' => 'partial',
        'finalized_at' => CarbonImmutable::parse('2026-02-01 01:00:00 UTC'),
        'due_at' => CarbonImmutable::parse('2026-02-08 00:00:00 UTC'),
    ]);
    // The fixture's original monthly contract now begins at the PPO cutoff.
    $dir = d204bControlDir();
    $wPpo = d204bSpawn('reconcile_ppo', ['business_id' => $f4['business_id'], 'period_start' => '2026-02-23 00:00:00 Asia/Karachi', 'cutoff' => '2026-03-01 00:00:00 UTC', 'admin_id' => $f4['admin_id']], $dir, 'ppo-reconcile');
    $wMonthly = d204bSpawn('initialize', ['business_id' => $f4['business_id'], 'version_id' => $f4['version_id'], 'effective_at' => '2026-03-03 00:00:00 UTC', 'admin_id' => $f4['admin_id']], $dir, 'monthly-init');
    d204bRelease($dir);
    $rPpo = d204bCollect($wPpo);
    $rMonthly = d204bCollect($wMonthly);
    d204bAssert(($rPpo['ok'] ?? false) && ($rMonthly['ok'] ?? false), 'PPO reconciliation/Monthly initialization race failed: '.($rPpo['error'] ?? $rMonthly['error'] ?? 'unknown'));
    $sub4 = BusinessSubscription::where('business_id', $f4['business_id'])->sole();
    d204bAssert($sub4->status === BusinessSubscription::STATUS_AWAITING_PAYMENT, 'Sub4 was not awaiting payment.');
    d204bAssert(SubscriptionInvoice::where('business_id', $f4['business_id'])->count() === 1, 'PPO reconciliation duplicated Monthly invoice.');
    $freshPpo = $ppoStmt->fresh();
    d204bAssert((int) $freshPpo->outstanding_minor === 15000 && (int) $freshPpo->settled_minor === 10000, 'PPO historical statement balance mutated during monthly initialization.');
    d204bReport('6_ppo_reconciliation_vs_monthly_initialization', ['ppo_outstanding' => 15000, 'ppo_settled' => 10000]);

    // Scenario 7: A rolled-back initializer must leave no subscription, invoice or
    // audit entry; a waiting initializer then retries against the clean committed state.
    echo "SCENARIO_7_START\n";
    $f7 = d204bFixture('ROLLBACK');
    $payload7 = ['business_id' => $f7['business_id'], 'version_id' => $f7['version_id'], 'effective_at' => $effectiveAt, 'admin_id' => $f7['admin_id']];
    $dir = d204bControlDir();
    $wRollback = d204bSpawn('initialize_rollback', $payload7 + ['control' => $dir], $dir, 'rollback');
    d204bRelease($dir);
    $deadline = microtime(true) + 10;
    while (! file_exists($dir.'/transaction-open') && microtime(true) < $deadline) usleep(20000);
    d204bAssert(file_exists($dir.'/transaction-open'), 'Rollback worker never opened transaction.');
    $wRetry = d204bSpawn('initialize_retry', $payload7, $dir, 'retry');
    usleep(200000);
    file_put_contents($dir.'/release-rollback', 'release');
    $rRollback = d204bCollect($wRollback);
    $rRetry = d204bCollect($wRetry);
    @unlink($dir.'/transaction-open'); @unlink($dir.'/release-rollback'); @rmdir($dir);
    d204bAssert(($rRollback['ok'] ?? false) && ($rRetry['ok'] ?? false), 'Rollback/retry race failed.');
    d204bAssert(BusinessSubscription::where('business_id', $f7['business_id'])->count() === 1, 'Rollback/retry left duplicate subscription.');
    d204bAssert(SubscriptionInvoice::where('business_id', $f7['business_id'])->count() === 1, 'Rollback/retry left duplicate invoice.');
    d204bAssert(SubscriptionAuditRecord::where('business_id', $f7['business_id'])->where('event_type', 'subscription_no_trial_initialized')->count() === 1, 'Rollback/retry left duplicated initialization audit.');
    d204bReport('7_rollback_then_retry', ['subscriptions' => 1, 'invoices' => 1]);

    echo "ALL_D204B_POSTGRES_CONCURRENCY_SCENARIOS_PASS\n";
}

if ($mode === 'run') {
    try { d204bRunScenarios(); }
    catch (Throwable $exception) { fwrite(STDERR, 'D204B_FAIL: '.$exception->getMessage().PHP_EOL.$exception->getTraceAsString().PHP_EOL); exit(1); }
    exit(0);
}

d204bFail('Usage: D204BNoTrialMonthlyConcurrency.php guard|migrate|run (or worker <operation> ...)');
