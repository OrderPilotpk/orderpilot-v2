<?php

// Run only against an explicitly provisioned local PostgreSQL disposable database:
// D204_DISPOSABLE_PG=1, DB_URL empty, D204_IDENTITY_FILE and DB_* set for this run.
// Every parent and spawned PHP worker repeats the connection identity checks.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Billing\BillingContractService;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialCutoffReconciliationService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialBillingCollection;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Http\Controllers\Api\V1\RestaurantOrderController;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Synthetic guard-test switches: they change only in-memory Laravel configuration and
// must be used with mode=guard; the DB_URL/config URL cases abort before connecting.
if (getenv('D204_NEGATIVE_CONFIG_URL') === '1') {
    config()->set('database.connections.pgsql.url', 'postgresql://synthetic.invalid/no-database');
}

function d204Fail(string $message): never { throw new RuntimeException($message); }
function d204Assert(bool $condition, string $message): void { if (! $condition) d204Fail($message); }

function d204SafeDatabase(): void
{
    $root = realpath(dirname(__DIR__, 2));
    $markerPath = (string) getenv('D204_IDENTITY_FILE');
    $markerRealPath = $markerPath !== '' ? realpath($markerPath) : false;
    if (! $root || ! $markerRealPath || dirname($markerRealPath) !== $root
        || ! preg_match('/^\.tmp-d204a-identity-[a-f0-9]{32}\.json$/D', basename($markerRealPath))) {
        d204Fail('D204 safety: local run-specific identity file is required.');
    }
    $marker = json_decode((string) file_get_contents($markerRealPath), true);
    if (! is_array($marker) || ! preg_match('/^[a-f0-9]{32}$/D', (string) ($marker['run_id'] ?? ''))
        || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['nonce'] ?? ''))
        || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['container_id'] ?? ''))
        || ! preg_match('/^sha256:[a-f0-9]{64}$/D', (string) ($marker['image_id'] ?? ''))
        || ! filter_var($marker['server_address'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        || ! ctype_digit((string) ($marker['host_port'] ?? ''))
        || (int) $marker['host_port'] < 1 || (int) $marker['host_port'] > 65535) {
        d204Fail('D204 safety: identity marker is malformed.');
    }
    $database = 'orderpilot_d204a_'.$marker['run_id'].'_test';
    $role = 'd204a_test_role';
    $pgsql = config('database.connections.pgsql');
    if (getenv('D204_DISPOSABLE_PG') !== '1' || getenv('APP_ENV') !== 'testing'
        || app()->configurationIsCached() || file_exists(dirname(__DIR__, 2).'/bootstrap/cache/config.php')) {
        d204Fail('D204 safety: explicit opt-in, testing environment and uncached Laravel configuration are required.');
    }
    if (trim((string) getenv('DB_URL')) !== '' || trim((string) env('DB_URL')) !== '' || trim((string) ($pgsql['url'] ?? '')) !== '') {
        d204Fail('D204 safety: DB_URL is forbidden.');
    }
    if (getenv('DB_CONNECTION') !== 'pgsql' || config('database.default') !== 'pgsql'
        || ($pgsql['driver'] ?? null) !== 'pgsql' || getenv('DB_HOST') !== '127.0.0.1'
        || ($pgsql['host'] ?? null) !== '127.0.0.1' || getenv('DB_PORT') !== (string) $marker['host_port']
        || (string) ($pgsql['port'] ?? '') !== (string) $marker['host_port']
        || getenv('DB_DATABASE') !== $database || ($pgsql['database'] ?? null) !== $database
        || getenv('DB_USERNAME') !== $role || ($pgsql['username'] ?? null) !== $role
        || trim((string) getenv('DB_PASSWORD')) !== '') {
        d204Fail('D204 safety: effective Laravel configuration is not the approved local test connection.');
    }
    if (($marker['database'] ?? null) !== $database || ($marker['role'] ?? null) !== $role
        || getenv('D204_TEST_CONTAINER_ID') !== $marker['container_id']
        || getenv('D204_TEST_IMAGE_ID') !== $marker['image_id']
        || getenv('D204_TEST_SERVER_ADDRESS') !== $marker['server_address']
        || getenv('D204_TEST_HOST_PORT') !== $marker['host_port']) {
        d204Fail('D204 safety: run-specific container and database identity do not match.');
    }
    $connection = DB::connection('pgsql');
    $effective = $connection->getConfig();
    if (trim((string) ($effective['url'] ?? '')) !== '' || ($effective['host'] ?? null) !== '127.0.0.1'
        || (string) ($effective['port'] ?? '') !== (string) $marker['host_port']
        || ($effective['database'] ?? null) !== $database || ($effective['username'] ?? null) !== $role) {
        d204Fail('D204 safety: resolved PostgreSQL connection differs from the approved settings.');
    }
    $actual = $connection->selectOne('SELECT current_database() AS database_name, current_user AS role_name, host(inet_server_addr()) AS server_address, inet_server_port() AS server_port, current_setting(\'transaction_isolation\') AS isolation');
    $identity = $connection->selectOne('SELECT system_identifier FROM pg_control_system()');
    $provisioned = $connection->selectOne('SELECT run_id, nonce, system_identifier, container_id, image_id, host_port, server_address FROM d204a_test_identity');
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
        d204Fail('D204 safety: actual PostgreSQL server, role, isolation or run marker does not match.');
    }
}

try {
    d204SafeDatabase();
} catch (Throwable $exception) {
    $message = str_starts_with($exception->getMessage(), 'D204 safety:')
        ? $exception->getMessage()
        : 'D204 safety: database identity verification failed ('.get_class($exception).').';
    fwrite(STDERR, 'D204_REFUSED: '.$message.PHP_EOL);
    exit(1);
}
$mode = $argv[1] ?? '';
if ($mode === 'guard') { echo "D204_DISPOSABLE_IDENTITY_VERIFIED\n"; exit(0); }
if ($mode === 'migrate') {
    $exit = Artisan::call('migrate', ['--force' => true]);
    echo Artisan::output();
    exit($exit);
}

function d204Period(): array
{
    return ['start' => '2026-03-09 00:00:00 Asia/Karachi', 'cutoff' => '2026-03-11 12:00:00 UTC'];
}

function d204Business(string $label): Business
{
    $business = Business::create([
        'name' => $label, 'slug' => 'd204-'.Str::lower(Str::random(16)), 'type' => 'restaurant',
        'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
        'is_active' => true, 'approval_status' => 'approved',
    ]);
    app(BillingContractService::class)->create(
        $business->id, BusinessBillingContract::MODEL_PAY_PER_ORDER,
        CarbonImmutable::parse('2020-01-01 00:00:00 UTC'), 'D2.04A disposable concurrency fixture'
    );
    app(CommercialPricingVersionService::class)->create($business->id, [
        'rate_basis_points' => 1000, 'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
        'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => '2020-01-01 00:00:00 UTC',
    ]);
    return $business;
}

function d204Order(Business $business, string $label, string $status = 'completed', ?string $completedAt = null, ?string $createdAt = null): RestaurantOrder
{
    $customer = Customer::create(['business_id' => $business->id, 'name' => 'Concurrency fixture', 'phone' => '+923001'.random_int(1000000, 9999999)]);
    $order = RestaurantOrder::create([
        'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'D204-'.$label.'-'.Str::upper(Str::random(8)),
        'status' => $status, 'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '0',
        'discount' => '0', 'total' => '100.00', 'payment_method' => 'cod', 'payment_status' => 'paid',
        'source' => 'web', 'is_test' => false, 'placed_at' => $createdAt ?: '2026-03-10 10:00:00 UTC',
        'completed_at' => $completedAt, 'created_at' => $createdAt ?: now(), 'updated_at' => now(),
    ]);
    RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Meal', 'unit_price' => '100', 'quantity' => 1, 'line_total' => '100']);
    return $order;
}

function d204Fixture(string $label, string $status = 'completed', ?string $completedAt = null, ?string $createdAt = null): array
{
    $business = d204Business($label);
    $order = d204Order($business, $label, $status, $completedAt, $createdAt);
    return ['business_id' => (string) $business->id, 'order_id' => (string) $order->id] + d204Period();
}

function d204Work(string $op, array $payload): array
{
    $business = Business::withoutGlobalScopes()->findOrFail($payload['business_id']);
    $start = CarbonImmutable::parse($payload['start']);
    $cutoff = CarbonImmutable::parse($payload['cutoff']);
    return match ($op) {
        'close' => (function () use ($business, $start, $cutoff): array {
            $statement = app(CommercialCutoffReconciliationService::class)->closeInternally($business, $start, $cutoff, 'd204-test-admin', 'D2.04A concurrency close');
            return ['statement_id' => $statement->id, 'status' => $statement->statement_status, 'amount_minor' => (int) $statement->final_payable_minor];
        })(),
        'reconcile' => app(CommercialCutoffReconciliationService::class)->reconcile($business, $start, $cutoff, 'd204-test-admin', 'D2.04A concurrent reconciliation'),
        'bill' => ['entry_id' => app(CommercialOrderBillingService::class)->process($payload['order_id'])?->id],
        'complete' => d204Complete($payload, false),
        'legacy_complete' => d204Complete($payload, true),
        'finalize' => (function () use ($business, $start, $cutoff, $payload): array {
            $service = app(CommercialStatementService::class);
            $statement = $service->generateDraft($business->id, $start->utc(), $cutoff->utc(), 'd204-test-admin');
            if (isset($payload['statement_id']) && (string) $statement->id !== (string) $payload['statement_id']) d204Fail('Open statement identity changed during race.');
            $closed = $service->finalize($statement, 'd204-test-admin', 'D2.04A concurrency finalize');
            return ['statement_id' => $closed->id, 'status' => $closed->statement_status, 'amount_minor' => (int) $closed->final_payable_minor];
        })(),
        default => d204Fail('Unknown D204 worker operation: '.$op),
    };
}

function d204Complete(array $payload, bool $legacy): array
{
    $at = CarbonImmutable::parse($payload['at']);
    Carbon::setTestNow($at);
    CarbonImmutable::setTestNow($at);
    $order = RestaurantOrder::withoutGlobalScopes()->findOrFail($payload['order_id']);
    if ($legacy) {
        CurrentBusinessResolver::set(Business::withoutGlobalScopes()->findOrFail($payload['business_id']));
        $request = Request::create('/api/v1/restaurant/orders/'.$order->id.'/status', 'PATCH', ['status' => 'completed']);
        $response = app(RestaurantOrderController::class)->updateStatus($request, (string) $order->id);
        if ($response->getStatusCode() !== 200) d204Fail('Legacy status endpoint did not complete through the canonical service.');
    } else {
        app(RestaurantOrderActionService::class)->complete($order, null);
    }
    $fresh = RestaurantOrder::withoutGlobalScopes()->findOrFail($order->id);
    return ['order_id' => (string) $fresh->id, 'status' => $fresh->status, 'completed_at' => $fresh->completed_at?->toIso8601String()];
}

if ($mode === 'worker') {
    $op = $argv[2] ?? '';
    $payload = json_decode(base64_decode($argv[3] ?? '', true) ?: '', true);
    $control = $argv[4] ?? '';
    $slot = $argv[5] ?? 'worker';
    if (! is_array($payload) || ! is_dir($control)) d204Fail('Worker payload/control directory invalid.');
    file_put_contents($control.'/ready-'.$slot, 'ready');
    for ($i = 0; $i < 600 && ! file_exists($control.'/go'); $i++) usleep(50000);
    if (! file_exists($control.'/go')) d204Fail('Worker launch barrier timed out.');
    try { echo json_encode(['ok' => true, 'result' => d204Work($op, $payload)], JSON_UNESCAPED_SLASHES).PHP_EOL; }
    catch (Throwable $exception) { echo json_encode(['ok' => false, 'error' => $exception->getMessage(), 'code' => $exception->getCode()], JSON_UNESCAPED_SLASHES).PHP_EOL; }
    exit(0);
}

function d204ControlDir(): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'d204a-'.Str::random(16);
    if (! mkdir($dir)) d204Fail('Could not create worker control directory.');
    return $dir;
}

function d204Spawn(string $op, array $payload, string $dir, string $slot): array
{
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' worker '.escapeshellarg($op).' '.escapeshellarg(base64_encode(json_encode($payload))).' '.escapeshellarg($dir).' '.escapeshellarg($slot);
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) d204Fail('Could not start a separate PostgreSQL application worker.');
    $deadline = microtime(true) + 10;
    while (! file_exists($dir.'/ready-'.$slot) && microtime(true) < $deadline) usleep(20000);
    if (! file_exists($dir.'/ready-'.$slot)) d204Fail('Application worker did not become ready.');
    return ['process' => $process, 'pipes' => $pipes, 'slot' => $slot, 'dir' => $dir, 'op' => $op];
}

function d204Release(string $dir): void { file_put_contents($dir.'/go', 'go'); }

function d204AwaitSleep(string $queryLike): void
{
    $deadline = microtime(true) + 10;
    do {
        $activity = DB::selectOne("SELECT pid FROM pg_stat_activity WHERE datname = current_database() AND state = 'active' AND wait_event = 'PgSleep' AND query ILIKE ? LIMIT 1", ['%'.$queryLike.'%']);
        if ($activity) return;
        usleep(20000);
    } while (microtime(true) < $deadline);
    d204Fail('Worker did not reach the controlled PostgreSQL transaction barrier: '.$queryLike);
}

function d204Collect(array $worker): array
{
    $stdout = stream_get_contents($worker['pipes'][1]);
    $stderr = stream_get_contents($worker['pipes'][2]);
    fclose($worker['pipes'][1]); fclose($worker['pipes'][2]);
    $exit = proc_close($worker['process']);
    @unlink($worker['dir'].'/go'); @unlink($worker['dir'].'/ready-'.$worker['slot']); @rmdir($worker['dir']);
    $result = json_decode(trim($stdout), true);
    if (! is_array($result)) d204Fail('Worker returned invalid output for '.$worker['op'].': '.trim($stderr).' '.trim($stdout));
    $result['exit_code'] = $exit;
    if ($stderr !== '') $result['stderr'] = trim($stderr);
    return $result;
}

function d204InstallPause(string $target, ?string $id = null): void
{
    if ($target === 'order') {
        $quoted = DB::connection()->getPdo()->quote((string) $id);
        DB::unprepared('CREATE OR REPLACE FUNCTION d204a_test_pause_order() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF NEW.id::text = '.$quoted.' AND NEW.status = \'completed\' THEN PERFORM pg_sleep(2); END IF; RETURN NEW; END $$');
        DB::unprepared('DROP TRIGGER IF EXISTS d204a_test_pause_order_trigger ON restaurant_orders');
        DB::unprepared('CREATE TRIGGER d204a_test_pause_order_trigger BEFORE UPDATE ON restaurant_orders FOR EACH ROW EXECUTE FUNCTION d204a_test_pause_order()');
        return;
    }
    if ($target === 'statement') {
        DB::unprepared('CREATE OR REPLACE FUNCTION d204a_test_pause_statement() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM pg_sleep(2); RETURN NEW; END $$');
        DB::unprepared('DROP TRIGGER IF EXISTS d204a_test_pause_statement_trigger ON business_billing_statements');
        DB::unprepared('CREATE TRIGGER d204a_test_pause_statement_trigger BEFORE INSERT ON business_billing_statements FOR EACH ROW EXECUTE FUNCTION d204a_test_pause_statement()');
        return;
    }
    if ($target === 'entry') {
        DB::unprepared('CREATE OR REPLACE FUNCTION d204a_test_pause_entry() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM pg_sleep(2); RETURN NEW; END $$');
        DB::unprepared('DROP TRIGGER IF EXISTS d204a_test_pause_entry_trigger ON order_billing_entries');
        DB::unprepared('CREATE TRIGGER d204a_test_pause_entry_trigger BEFORE INSERT ON order_billing_entries FOR EACH ROW EXECUTE FUNCTION d204a_test_pause_entry()');
        return;
    }
    d204Fail('Unknown pause trigger target.');
}

function d204DropPause(string $target): void
{
    $map = ['order' => ['d204a_test_pause_order_trigger', 'restaurant_orders', 'd204a_test_pause_order'],
        'statement' => ['d204a_test_pause_statement_trigger', 'business_billing_statements', 'd204a_test_pause_statement'],
        'entry' => ['d204a_test_pause_entry_trigger', 'order_billing_entries', 'd204a_test_pause_entry']];
    [$trigger, $table, $function] = $map[$target];
    DB::unprepared("DROP TRIGGER IF EXISTS $trigger ON $table");
    DB::unprepared("DROP FUNCTION IF EXISTS $function()");
}

function d204Report(string $name, array $details = []): void { echo $name.' PASS '.json_encode($details, JSON_UNESCAPED_SLASHES).PHP_EOL; }
function d204ClosePayload(array $fixture): array { return ['business_id' => $fixture['business_id'], 'start' => $fixture['start'], 'cutoff' => $fixture['cutoff']]; }
function d204Statement(array $fixture): BusinessBillingStatement
{
    return BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $fixture['business_id'])
        ->where('period_start', CarbonImmutable::parse($fixture['start'])->utc())->where('period_end', CarbonImmutable::parse($fixture['cutoff'])->utc())->sole();
}

function d204RunScenarios(): void
{
    $period = d204Period();
    $cutoff = CarbonImmutable::parse($period['cutoff']);

    // A: Completion is already in its SQL update while close competes for Business.
    $f = d204Fixture('A', 'ready', null, '2026-03-10 09:00:00 UTC');
    d204InstallPause('order', $f['order_id']);
    $dir = d204ControlDir(); $complete = d204Spawn('complete', $f + ['at' => $cutoff->subSecond()->toIso8601String()], $dir, 'a-complete'); d204Release($dir);
    d204AwaitSleep('restaurant_orders');
    $close = d204Spawn('close', d204ClosePayload($f), $dir, 'a-close');
    $a1 = d204Collect($complete); $a2 = d204Collect($close); d204DropPause('order');
    d204Assert(($a1['ok'] ?? false) && ($a2['ok'] ?? false), 'Scenario A workers failed.');
    $s = d204Statement($f);
    d204Assert($s->statement_status === BusinessBillingStatement::STATUS_FINALIZED && (int) $s->final_payable_minor === 1000, 'A closure omitted or mispriced the pre-cutoff completion.');
    d204Assert(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $f['order_id'])->count() === 1 && BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 1, 'A created duplicate or missing financial rows.');
    d204Assert(CarbonImmutable::parse($a1['result']['completed_at'])->lessThan($cutoff), 'A authoritative completion timestamp is not before cutoff.');
    d204Report('A_completion_before_cutoff_vs_close', ['statement_minor' => (int) $s->final_payable_minor, 'items' => 1]);

    // B: Close owns Business first; completion waits and receives a post-cutoff timestamp.
    $f = d204Fixture('B', 'ready', null, '2026-03-10 09:00:00 UTC');
    d204InstallPause('statement');
    $dir = d204ControlDir(); $close = d204Spawn('close', d204ClosePayload($f), $dir, 'b-close'); d204Release($dir); d204AwaitSleep('business_billing_statements');
    $complete = d204Spawn('complete', $f + ['at' => $cutoff->addMinute()->toIso8601String()], $dir, 'b-complete');
    $b1 = d204Collect($close); $b2 = d204Collect($complete); d204DropPause('statement');
    d204Assert(($b1['ok'] ?? false) && ($b2['ok'] ?? false), 'Scenario B workers failed.');
    $s = d204Statement($f); $itemCount = BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count();
    d204Assert((int) $s->final_payable_minor === 0 && $itemCount === 0 && CarbonImmutable::parse($b2['result']['completed_at'])->greaterThanOrEqualTo($cutoff), 'B post-close completion leaked into the closed segment.');
    app(CommercialOrderBillingService::class)->process($f['order_id']);
    d204Assert(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $f['order_id'])->count() === 1, 'B delayed post-cutoff billing retry did not preserve the later fee.');
    d204Assert(BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 0, 'B delayed post-cutoff billing retry altered finalized history.');
    d204Report('B_close_before_completion', ['historical_statement_minor' => 0, 'post_cutoff_entry_count' => 1]);

    // C1: Billing worker already owns the barrier when closure begins.
    $f = d204Fixture('C1', 'completed', '2026-03-11 10:00:00 UTC', '2026-03-10 09:00:00 UTC');
    d204InstallPause('entry'); $dir = d204ControlDir(); $bill = d204Spawn('bill', $f, $dir, 'c1-bill'); d204Release($dir); d204AwaitSleep('order_billing_entries');
    $close = d204Spawn('close', d204ClosePayload($f), $dir, 'c1-close'); $c1 = d204Collect($bill); $c2 = d204Collect($close); d204DropPause('entry');
    d204Assert(($c1['ok'] ?? false) && ($c2['ok'] ?? false), 'Scenario C1 workers failed.');
    $s = d204Statement($f);
    d204Assert((int) $s->final_payable_minor === 1000 && OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $f['order_id'])->count() === 1 && BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 1, 'C1 duplicate billing or closing failed.');
    d204Report('C1_delayed_billing_worker_then_close', ['statement_minor' => 1000, 'entry_count' => 1]);

    // C2: Closure owns the barrier and reconciles while a delayed worker queues behind it.
    $f = d204Fixture('C2', 'completed', '2026-03-11 10:00:00 UTC', '2026-03-10 09:00:00 UTC');
    d204InstallPause('entry'); d204InstallPause('statement'); $dir = d204ControlDir(); $close = d204Spawn('close', d204ClosePayload($f), $dir, 'c2-close'); d204Release($dir); d204AwaitSleep('order_billing_entries');
    $bill = d204Spawn('bill', $f, $dir, 'c2-bill');
    $c1 = d204Collect($close); $c2 = d204Collect($bill); d204DropPause('entry'); d204DropPause('statement');
    d204Assert(($c1['ok'] ?? false) && ($c2['ok'] ?? false), 'Scenario C2 workers failed.');
    $s = d204Statement($f);
    d204Assert((int) $s->final_payable_minor === 1000 && OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $f['order_id'])->count() === 1 && BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 1, 'C2 duplicate/missing fee under delayed retry.');
    d204Report('C2_close_then_delayed_billing_worker', ['statement_minor' => 1000, 'entry_count' => 1]);

    // D: Two separate close workers contend for the same Business barrier.
    $f = d204Fixture('D', 'completed', '2026-03-11 10:00:00 UTC', '2026-03-10 09:00:00 UTC');
    d204InstallPause('statement'); $dir = d204ControlDir(); $d1 = d204Spawn('close', d204ClosePayload($f), $dir, 'd-close-1'); d204Release($dir); d204AwaitSleep('business_billing_statements');
    $d2 = d204Spawn('close', d204ClosePayload($f), $dir, 'd-close-2'); $r1 = d204Collect($d1); $r2 = d204Collect($d2); d204DropPause('statement');
    d204Assert(($r1['ok'] ?? false) && ($r2['ok'] ?? false) && $r1['result']['statement_id'] === $r2['result']['statement_id'], 'D concurrent close did not converge on one statement.');
    $s = d204Statement($f);
    d204Assert(BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $f['business_id'])->where('period_start', $s->period_start)->where('period_end', $s->period_end)->count() === 1, 'D produced duplicate statements.');
    d204Assert(BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 1 && CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $f['business_id'])->where('action', 'ppo_cutoff_closed')->count() === 1, 'D duplicated membership or close audit.');
    d204Report('D_simultaneous_closures', ['same_statement' => true, 'close_audits' => 1]);

    // E1: Reconciliation owns the barrier; finalizer waits then sees complete entries.
    $f = d204Fixture('E1', 'completed', '2026-03-11 10:00:00 UTC', '2026-03-10 09:00:00 UTC');
    $draft = app(CommercialStatementService::class)->generateDraft($f['business_id'], CarbonImmutable::parse($f['start'])->utc(), $cutoff, 'd204-test-admin');
    d204InstallPause('entry'); $dir = d204ControlDir(); $rec = d204Spawn('reconcile', d204ClosePayload($f), $dir, 'e1-reconcile'); d204Release($dir); d204AwaitSleep('order_billing_entries');
    $fin = d204Spawn('finalize', d204ClosePayload($f) + ['statement_id' => $draft->id], $dir, 'e1-finalize'); $e1 = d204Collect($rec); $e2 = d204Collect($fin); d204DropPause('entry');
    d204Assert(($e1['ok'] ?? false) && ($e2['ok'] ?? false), 'E1 reconciliation/finalization race failed.');
    $s = d204Statement($f); d204Assert($s->statement_status === BusinessBillingStatement::STATUS_FINALIZED && (int) $s->final_payable_minor === 1000, 'E1 finalizer did not use reconciled fee.');
    d204Report('E1_reconciliation_before_finalization', ['statement_minor' => 1000]);

    // E2: Finalization wins first, must fail closed on a missing entry, then reconciliation fills it.
    $f = d204Fixture('E2', 'completed', '2026-03-11 10:00:00 UTC', '2026-03-10 09:00:00 UTC');
    $draft = app(CommercialStatementService::class)->generateDraft($f['business_id'], CarbonImmutable::parse($f['start'])->utc(), $cutoff, 'd204-test-admin');
    $dir = d204ControlDir(); $fin = d204Spawn('finalize', d204ClosePayload($f) + ['statement_id' => $draft->id], $dir, 'e2-finalize'); d204Release($dir); $e1 = d204Collect($fin);
    d204Assert(! ($e1['ok'] ?? true) && str_contains($e1['error'] ?? '', 'COMMERCIAL_STATEMENT_BILLING_ENTRIES_INCOMPLETE'), 'E2 finalizer did not safely reject unresolved billing.');
    d204Assert($draft->fresh()->statement_status === BusinessBillingStatement::STATUS_OPEN, 'E2 failed finalization changed statement state.');
    $dir = d204ControlDir(); $rec = d204Spawn('reconcile', d204ClosePayload($f), $dir, 'e2-reconcile'); d204Release($dir); $e2 = d204Collect($rec);
    d204Assert(($e2['ok'] ?? false) && $draft->fresh()->statement_status === BusinessBillingStatement::STATUS_OPEN, 'E2 reconciliation altered statement status.');
    d204Report('E2_finalization_before_reconciliation', ['finalized_early' => false, 'statement_status' => 'open']);

    // F: Event time exactly at cutoff is excluded by [start, cutoff).
    $f = d204Fixture('F', 'ready', null, '2026-03-10 09:00:00 UTC');
    $dir = d204ControlDir(); $complete = d204Spawn('complete', $f + ['at' => $cutoff->toIso8601String()], $dir, 'f-complete'); d204Release($dir); $fr = d204Collect($complete);
    d204Assert(($fr['ok'] ?? false) && CarbonImmutable::parse($fr['result']['completed_at'])->equalTo($cutoff), 'F completion timestamp did not equal the exclusive cutoff.');
    $dir = d204ControlDir(); $close = d204Spawn('close', d204ClosePayload($f), $dir, 'f-close'); d204Release($dir); $fc = d204Collect($close);
    d204Assert(($fc['ok'] ?? false), 'F close failed.'); $s = d204Statement($f);
    d204Assert((int) $s->final_payable_minor === 0 && BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 0, 'F cutoff event was charged to the preceding segment.');
    app(CommercialOrderBillingService::class)->process($f['order_id']);
    d204Assert(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $f['order_id'])->count() === 1 && BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 0, 'F exact-cutoff order was lost or inserted into prior statement.');
    d204Report('F_completion_exactly_at_cutoff', ['prior_segment_minor' => 0, 'next_segment_entry' => 1]);

    // G: An order placed before cutoff but completed after it belongs to the later segment.
    $f = d204Fixture('G', 'ready', null, '2026-03-10 09:00:00 UTC');
    $dir = d204ControlDir(); $complete = d204Spawn('complete', $f + ['at' => $cutoff->addSecond()->toIso8601String()], $dir, 'g-complete'); d204Release($dir); $gr = d204Collect($complete);
    d204Assert(($gr['ok'] ?? false) && CarbonImmutable::parse($gr['result']['completed_at'])->greaterThan($cutoff), 'G completion was not after cutoff.');
    $dir = d204ControlDir(); $close = d204Spawn('close', d204ClosePayload($f), $dir, 'g-close'); d204Release($dir); $gc = d204Collect($close);
    d204Assert(($gc['ok'] ?? false), 'G close failed.'); $s = d204Statement($f);
    d204Assert((int) $s->final_payable_minor === 0 && BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 0, 'G created a historical fee.');
    app(CommercialOrderBillingService::class)->process($f['order_id']);
    d204Assert(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $f['order_id'])->count() === 1, 'G later completion fee was lost.');
    d204Report('G_created_before_completed_after_cutoff', ['prior_segment_minor' => 0, 'later_entry_count' => 1]);

    // H: Legacy generic status endpoint must delegate to the canonical barrier.
    $f = d204Fixture('H', 'ready', null, '2026-03-10 09:00:00 UTC');
    d204InstallPause('order', $f['order_id']); $dir = d204ControlDir(); $complete = d204Spawn('legacy_complete', $f + ['at' => $cutoff->subSecond()->toIso8601String()], $dir, 'h-legacy'); d204Release($dir); d204AwaitSleep('restaurant_orders');
    $close = d204Spawn('close', d204ClosePayload($f), $dir, 'h-close'); $h1 = d204Collect($complete); $h2 = d204Collect($close); d204DropPause('order');
    d204Assert(($h1['ok'] ?? false) && ($h2['ok'] ?? false), 'H legacy completion path failed.'); $s = d204Statement($f);
    d204Assert((int) $s->final_payable_minor === 1000 && BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $s->id)->count() === 1, 'H legacy path bypassed the shared completion barrier.');
    d204Report('H_legacy_status_completion', ['statement_minor' => 1000, 'path' => 'RestaurantOrderController.updateStatus -> complete']);

    // I: A PostgreSQL 40001 rollback during entry creation is retried from the transaction boundary.
    $f = d204Fixture('I', 'completed', '2026-03-11 10:00:00 UTC', '2026-03-10 09:00:00 UTC');
    DB::unprepared('CREATE SEQUENCE d204a_retry_once_seq START 1');
    DB::unprepared("CREATE OR REPLACE FUNCTION d204a_test_retry_once() RETURNS trigger LANGUAGE plpgsql AS $$ DECLARE n bigint; BEGIN n := nextval('d204a_retry_once_seq'); IF n = 1 THEN RAISE EXCEPTION 'D204 forced transaction rollback' USING ERRCODE = '40001'; END IF; RETURN NEW; END $$");
    DB::unprepared('CREATE TRIGGER d204a_test_retry_once_trigger BEFORE INSERT ON order_billing_entries FOR EACH ROW EXECUTE FUNCTION d204a_test_retry_once()');
    $dir = d204ControlDir(); $bill = d204Spawn('bill', $f, $dir, 'i-bill'); d204Release($dir); $ir = d204Collect($bill);
    DB::unprepared('DROP TRIGGER IF EXISTS d204a_test_retry_once_trigger ON order_billing_entries'); DB::unprepared('DROP FUNCTION IF EXISTS d204a_test_retry_once()'); DB::unprepared('DROP SEQUENCE IF EXISTS d204a_retry_once_seq');
    d204Assert(($ir['ok'] ?? false), 'I retry did not recover from PostgreSQL 40001: '.($ir['error'] ?? 'unknown failure'));
    d204Assert(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $f['order_id'])->count() === 1 && OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $f['order_id'])->sole()->billing_status === OrderBillingEntry::STATUS_CHARGED, 'I left partial/duplicate billing after retry.');
    d204Report('I_retry_after_postgresql_transaction_rollback', ['sqlstate' => '40001', 'entry_count' => 1, 'transaction' => 'service callback retried']);

    // Financial history and tenant isolation remain independent of the new cutoff segment.
    $f = d204Fixture('PAY', 'completed', '2026-03-10 10:00:00 UTC', '2026-03-10 09:00:00 UTC');
    $priorStart = CarbonImmutable::parse('2026-03-02 00:00:00 Asia/Karachi')->utc();
    $priorEnd = CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi')->utc();
    $old = d204Order(Business::withoutGlobalScopes()->findOrFail($f['business_id']), 'PAY-OLD', 'completed', '2026-03-03 12:00:00 UTC', '2026-03-03 11:00:00 UTC');
    app(CommercialOrderBillingService::class)->process((string) $old->id);
    $statementService = app(CommercialStatementService::class);
    $oldStatement = $statementService->finalize($statementService->generateDraft($f['business_id'], $priorStart, $priorEnd), 'd204-test-admin', 'Historical debt fixture');
    app(CommercialCollectionService::class)->record($f['business_id'], $oldStatement->id, 250, ['idempotency_key' => 'd204-'.$old->id, 'recorded_by_id' => 'd204-test-admin']);
    $other = d204Fixture('TENANT', 'completed', '2026-03-10 10:00:00 UTC', '2026-03-10 09:00:00 UTC');
    $close = app(CommercialCutoffReconciliationService::class)->closeInternally(Business::withoutGlobalScopes()->findOrFail($f['business_id']), CarbonImmutable::parse($f['start']), $cutoff, 'd204-test-admin', 'Historical balance separation');
    d204Assert(OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $other['order_id'])->count() === 0, 'Financial closing crossed tenant boundaries.');
    d204Assert((int) $oldStatement->fresh()->settled_minor === 250 && (int) $oldStatement->fresh()->outstanding_minor === 750 && CommercialBillingCollection::withoutGlobalScopes()->where('business_billing_statement_id', $oldStatement->id)->count() === 1, 'Existing partial collection or balance was modified.');
    d204Assert((int) $close->fresh()->final_payable_minor === 1000 && BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $close->id)->where('restaurant_order_id', $old->id)->count() === 0, 'New cutoff amount mixed with historical statement debt.');
    d204Report('financial_history_and_tenant_isolation', ['old_settled_minor' => 250, 'old_outstanding_minor' => 750, 'new_cutoff_minor' => 1000, 'foreign_entries' => 0]);

    echo "ALL_D204A_POSTGRES_CONCURRENCY_SCENARIOS_PASS\n";
}

if ($mode === 'run') {
    try { d204RunScenarios(); }
    catch (Throwable $exception) { fwrite(STDERR, 'D204A_FAIL: '.$exception->getMessage().PHP_EOL.$exception->getTraceAsString().PHP_EOL); exit(1); }
    exit(0);
}

d204Fail('Usage: D204PpoFinancialClosure.php guard|migrate|run (or worker <operation> ...)');
