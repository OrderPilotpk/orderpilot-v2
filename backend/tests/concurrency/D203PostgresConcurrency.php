<?php

// Set D203_DISPOSABLE_PG=1, D203_IDENTITY_FILE and DB_* for a freshly provisioned local PostgreSQL test cluster.
// Separate PHP processes provide separate physical connections.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\BusinessStaffSeatService;
use App\Domain\SubscriptionBilling\CalendarBillingAnchor;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanChangeService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPaymentProof;
use App\Models\SubscriptionPlanChange;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

function d203AssertSafeDatabase(): void {
    $pgsql = config('database.connections.pgsql');
    if (getenv('D203_DISPOSABLE_PG') !== '1' || app()->configurationIsCached() || file_exists(dirname(__DIR__, 2).'/bootstrap/cache/config.php')) {
        throw new RuntimeException('D203 safety: explicit opt-in and uncached configuration are required.');
    }
    if (trim((string)getenv('DB_URL')) !== '' || trim((string)env('DB_URL')) !== '' || trim((string)($pgsql['url'] ?? '')) !== '') {
        throw new RuntimeException('D203 safety: DB_URL is forbidden.');
    }
    if (config('database.default') !== 'pgsql' || ($pgsql['driver'] ?? null) !== 'pgsql' || ($pgsql['host'] ?? null) !== '127.0.0.1' || !ctype_digit((string)($pgsql['port'] ?? '')) || ($pgsql['username'] ?? null) !== 'd203_test_role') {
        throw new RuntimeException('D203 safety: only an explicit local PostgreSQL test connection is allowed.');
    }
    $name = (string)($pgsql['database'] ?? '');
    if (!preg_match('/^orderpilot_d203_[a-f0-9]{32}$/D', $name)) {
        throw new RuntimeException('D203 safety: database name must be run-specific.');
    }
    $markerPath = (string)getenv('D203_IDENTITY_FILE');
    $root = realpath(dirname(__DIR__, 2));
    $resolved = $markerPath !== '' ? realpath($markerPath) : false;
    if (!$root || !$resolved || dirname($resolved) !== $root || !preg_match('/^\.tmp-d203-identity-[a-f0-9]{32}\.json$/D', basename($resolved))) {
        throw new RuntimeException('D203 safety: a local run-specific identity file is required.');
    }
    $marker = json_decode((string)file_get_contents($resolved), true);
    if (!is_array($marker) || !preg_match('/^[a-f0-9]{32}$/D', (string)($marker['run_id'] ?? '')) || !preg_match('/^[a-f0-9]{64}$/D', (string)($marker['nonce'] ?? '')) ||
        $name !== 'orderpilot_d203_'.$marker['run_id'] || (string)$pgsql['port'] !== (string)($marker['port'] ?? '') || ($marker['role'] ?? null) !== 'd203_test_role' ||
        !preg_match('/^[0-9]+$/D', (string)($marker['system_identifier'] ?? ''))) {
        throw new RuntimeException('D203 safety: identity file does not match configured test database.');
    }
    $connection = \Illuminate\Support\Facades\DB::connection('pgsql');
    $effective = $connection->getConfig();
    if (trim((string)($effective['url'] ?? '')) !== '' || ($effective['host'] ?? null) !== '127.0.0.1' || (string)($effective['port'] ?? '') !== (string)$marker['port'] ||
        ($effective['database'] ?? null) !== $name || ($effective['username'] ?? null) !== 'd203_test_role') {
        throw new RuntimeException('D203 safety: effective Laravel connection differs from the approved test configuration.');
    }
    $actual = $connection->selectOne('SELECT current_database() AS database_name, current_user AS role_name, host(inet_server_addr()) AS server_address, inet_server_port() AS server_port');
    $identity = $connection->selectOne('SELECT system_identifier FROM pg_control_system()');
    $provisioned = $connection->selectOne('SELECT run_id, nonce FROM d203_test_identity');
    $role = $connection->selectOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user');
    if ($actual?->database_name !== $name || $actual?->role_name !== 'd203_test_role' || $actual?->server_address !== '127.0.0.1' ||
        (string)$actual?->server_port !== (string)$marker['port'] || (string)$identity?->system_identifier !== (string)$marker['system_identifier'] ||
        $provisioned?->run_id !== $marker['run_id'] || !hash_equals($marker['nonce'], (string)$provisioned?->nonce) || $role?->rolsuper !== false) {
        throw new RuntimeException('D203 safety: PostgreSQL server or provisioning identity does not match.');
    }
}
if (getenv('D203_NEGATIVE_CONFIG_URL') === '1') config()->set('database.connections.pgsql.url', 'postgresql://invalid.invalid/synthetic');
try { d203AssertSafeDatabase(); }
catch (Throwable $e) { fwrite(STDERR, $e->getMessage().PHP_EOL); exit(1); }
if (($argv[1] ?? '') === 'guard') { echo "D203_DISPOSABLE_IDENTITY_VERIFIED\n"; exit; }
$now = CarbonImmutable::parse('2026-01-20 12:00:00 UTC');
CarbonImmutable::setTestNow($now); Carbon::setTestNow($now);

function fixture(int $targetLimit = 10): array {
    $fixtureNow=CarbonImmutable::parse('2026-01-20 12:00:00 UTC'); CarbonImmutable::setTestNow($fixtureNow); Carbon::setTestNow($fixtureNow);
    $business = Business::create(['name' => 'Concurrency test', 'slug' => 'd203-'.Str::random(10), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved']);
    $admin = User::create(['name'=>'D203 Admin', 'email'=>'d203-'.Str::random(12).'@example.test', 'password'=>'test', 'is_superadmin'=>true]);
    app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly');
    $basePlan = Plan::create(['id'=>'d203-'.Str::random(10), 'name'=>'Base', 'slug'=>'d203-base-'.Str::random(10), 'price_monthly'=>0, 'currency'=>'PKR', 'max_staff_users'=>5, 'features'=>[], 'is_public'=>true, 'is_active'=>true]);
    $targetPlan = Plan::create(['id'=>'d203-'.Str::random(10), 'name'=>'Target', 'slug'=>'d203-target-'.Str::random(10), 'price_monthly'=>0, 'currency'=>'PKR', 'max_staff_users'=>$targetLimit, 'features'=>[], 'is_public'=>true, 'is_active'=>true]);
    $versions = app(SubscriptionPlanVersionService::class);
    $base = $versions->create($basePlan->id, ['price_minor'=>1000,'currency'=>'PKR','staff_limit'=>5,'features_snapshot'=>[]], CarbonImmutable::parse('2026-01-01 UTC'), 'Base', null);
    $target = $versions->create($targetPlan->id, ['price_minor'=>2000,'currency'=>'PKR','staff_limit'=>$targetLimit,'features_snapshot'=>[]], CarbonImmutable::parse('2026-01-01 UTC'), 'Target', null);
    $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $base->id, CarbonImmutable::parse('2026-01-01 UTC'));
    $initial = SubscriptionInvoice::query()->where('subscription_id',$sub->id)->sole();
    $initial->update(['settled_minor'=>(int)$initial->final_payable_minor,'outstanding_minor'=>0,'collection_status'=>'paid']);
    $sub->update(['status'=>'active']);
    return ['business'=>$business->id,'sub'=>$sub->id,'base'=>$base->id,'target'=>$target->id,'admin'=>$admin->id,'boundary'=>$sub->current_period_end->toIso8601String(),'initial'=>$initial->id];
}
function schedule(array $f): array {
    $service=app(SubscriptionPlanChangeService::class); $business=Business::findOrFail($f['business']);
    $preview=$service->preview($business,$f['target']);
    if (!$preview['financially_safe']) throw new RuntimeException('Unsafe schedule: '.$preview['blocking_reason']);
    return $service->confirm($business,$f['target'],'Concurrency test',(string)Str::uuid(),$preview['state_version'],$f['admin']);
}
function issue(array $f): SubscriptionInvoice {
    $sub=BusinessSubscription::findOrFail($f['sub']); $boundary=CarbonImmutable::parse($f['boundary']);
    $at=$boundary->subDays(3); CarbonImmutable::setTestNow($at); Carbon::setTestNow($at);
    $end=app(CalendarBillingAnchor::class)->nextBoundary($boundary,(int)$sub->billing_anchor_day,'Asia/Karachi');
    return app(SubscriptionInvoiceService::class)->issueRenewal($sub,$at,$end);
}
function atBoundary(array $f): void { $at=CarbonImmutable::parse($f['boundary'])->addSecond(); CarbonImmutable::setTestNow($at); Carbon::setTestNow($at); }
function runScheduler(array $f): int { $at=CarbonImmutable::parse($f['boundary'])->subDays(3); CarbonImmutable::setTestNow($at); Carbon::setTestNow($at); return Artisan::call('subscription:generate-renewal-invoices',['--limit'=>500]); }
function settle(array $f): array {
    $renewal=issue($f);
    CommercialReceivingAccount::firstOrCreate(['method'=>'bank_transfer','account_number'=>'123456'],['label'=>'Bank','provider_name'=>'Test','account_title'=>'OrderPilot','is_active'=>true,'display_order'=>1]);
    $payment=app(SubscriptionPaymentService::class)->submit($f['business'],['amount_minor'=>(int)$renewal->final_payable_minor,'currency'=>'PKR','payment_method'=>'bank_transfer','external_reference'=>'D203-'.Str::random(10),'idempotency_key'=>(string)Str::uuid()],$f['admin']);
    SubscriptionPaymentProof::create(['subscription_payment_id'=>$payment->id,'business_id'=>$f['business'],'storage_disk'=>'local','file_path'=>'private/test/'.$payment->id.'.pdf','original_name'=>'receipt.pdf','mime_type'=>'application/pdf','file_size_bytes'=>1024,'sha256'=>hash('sha256',$payment->id),'uploaded_at'=>now(),'uploaded_by_type'=>'user','uploaded_by_id'=>$f['admin']]);
    return [$renewal->id,$payment->id];
}
function assertState(bool $condition,string $message): void { if (!$condition) throw new RuntimeException($message); }
function workers(array $f,array $ops,int $first): array {
    $token=Str::random(16); $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'d203-'.$token; mkdir($dir);
    $procs=[]; $pipes=[];
    foreach($ops as $i=>$op) {
        $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' worker '.escapeshellarg($op).' '.escapeshellarg(base64_encode(json_encode($f))).' '.escapeshellarg($dir).' '.($i===$first ? '0' : '800').' '.$i;
        $procs[$i]=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
    }
    for($j=0;$j<100;$j++){if(file_exists($dir.'/ready-0')&&file_exists($dir.'/ready-1'))break;usleep(50000);}
    assertState(file_exists($dir.'/ready-0')&&file_exists($dir.'/ready-1'),'Workers did not reach barrier');
    file_put_contents($dir.'/go','go'); $results=[];
    foreach($procs as $i=>$proc){$out=stream_get_contents($pipes[$i][1]);$err=stream_get_contents($pipes[$i][2]);fclose($pipes[$i][1]);fclose($pipes[$i][2]);$exit=proc_close($proc);$results[$i]=['op'=>$ops[$i],'exit'=>$exit,'out'=>trim($out),'err'=>trim($err)];}
    foreach(['go','ready-0','ready-1'] as $file) @unlink($dir.'/'.$file); rmdir($dir);
    return $results;
}
if(($argv[1]??'')==='worker') {
    [$op,$encoded,$dir,$delay]=array_slice($argv,2);
    $f=json_decode(base64_decode($encoded),true);
    $slot=(int)$argv[6]; file_put_contents($dir.'/ready-'.$slot,'ready');
    for($i=0;$i<200&&!file_exists($dir.'/go');$i++) usleep(50000);
    usleep((int)$delay*1000);
    try {
        $result=match($op) {
            'scheduler'=>runScheduler($f),
            'issue'=>issue($f)->id,
            'schedule'=>schedule($f)['id'],
            'cancel'=>app(SubscriptionPlanChangeService::class)->cancel(Business::findOrFail($f['business']),$f['change'],'Cancel race',$f['admin'])['status'],
            'verify'=>(function()use($f){atBoundary($f);return app(SubscriptionPaymentService::class)->verify($f['payment'],[['invoice_id'=>$f['renewal'],'amount_minor'=>$f['amount']]],$f['admin'])->status;})(),
            'lifecycle'=>(function()use($f){atBoundary($f);return app(SubscriptionLifecycleService::class)->evaluate($f['sub'],CarbonImmutable::now())->status;})(),
            'staff'=>(function()use($f){atBoundary($f);return app(BusinessStaffSeatService::class)->addMember(Business::findOrFail($f['business']),User::create(['name'=>'Staff','email'=>'d203-staff-'.Str::random(10).'@example.test','password'=>'test']))->id;})(),
        };
        echo json_encode(['ok'=>true,'result'=>$result]);
    } catch(Throwable $e) { echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'code'=>$e->getCode()]); }
    exit;
}

foreach (['40001','40P01'] as $sqlstate) {
    $attempts=0; $email='d203-retry-'.Str::random(12).'@example.test';
    \Illuminate\Support\Facades\DB::transaction(function()use(&$attempts,$email,$sqlstate){
        $attempts++;
        User::create(['name'=>'Retry test','email'=>$email,'password'=>'test']);
        if($attempts===1) { $message=$sqlstate==='40P01'?'deadlock detected':'serialization failure'; \Illuminate\Support\Facades\DB::statement("DO \$\$ BEGIN RAISE EXCEPTION '$message' USING ERRCODE = '$sqlstate'; END \$\$;"); }
    },3);
    assertState($attempts===2 && User::query()->where('email',$email)->count()===1,'retry did not roll back and rerun whole transaction for '.$sqlstate);
    echo 'transaction_retry_'.$sqlstate.'=2_attempts_one_row'.PHP_EOL;
}
$attempts=0; $email='d203-exhaust-'.Str::random(12).'@example.test';
try {
    \Illuminate\Support\Facades\DB::transaction(function()use(&$attempts,$email){
        $attempts++;
        User::create(['name'=>'Retry exhausted','email'=>$email,'password'=>'test']);
        \Illuminate\Support\Facades\DB::statement("DO \$\$ BEGIN RAISE EXCEPTION 'forced retry test' USING ERRCODE = '40001'; END \$\$;");
    },3);
    throw new RuntimeException('Retry exhaustion should fail');
} catch (\Illuminate\Database\QueryException $e) {
    assertState($attempts===3 && User::query()->where('email',$email)->count()===0,'retry exhaustion left partial writes');
    echo 'transaction_retry_exhausted=3_attempts_zero_rows'.PHP_EOL;
}
if (($argv[1]??'')==='retry') exit;

function resultOk(array $result): bool { return (bool)(json_decode($result['out'],true)['ok']??false); }
function report(string $name,array $results): void { echo $name.' '.json_encode($results,JSON_UNESCAPED_SLASHES).PHP_EOL; }
function renewals(array $f): array { return SubscriptionInvoice::query()->where('subscription_id',$f['sub'])->where('period_start',CarbonImmutable::parse($f['boundary']))->get()->all(); }
function paidFixture(int $targetLimit=10): array {
    $f=fixture($targetLimit); $change=schedule($f); $f['change']=$change['id'];
    [$f['renewal'],$f['payment']]=settle($f);
    $f['amount']=(int)SubscriptionInvoice::findOrFail($f['renewal'])->final_payable_minor;
    return $f;
}
for($ordering=0;$ordering<2;$ordering++) {
    $f=fixture(); schedule($f);
    $results=workers($f,['scheduler','scheduler'],$ordering);
    $invoices=renewals($f);
    assertState(count($invoices)===1 && $invoices[0]->plan_version_id===$f['target'] && (int)$invoices[0]->final_payable_minor===2000,'scheduler race duplicate/stale invoice');
    report('scheduler_vs_scheduler_'.$ordering,$results);
}
for($ordering=0;$ordering<2;$ordering++) {
    $f=fixture(); $results=workers($f,['issue','schedule'],$ordering);
    $invoices=renewals($f); $change=SubscriptionPlanChange::query()->where('subscription_id',$f['sub'])->first();
    assertState(count($invoices)===1,'issue/schedule duplicate invoice');
    assertState($change ? $invoices[0]->plan_version_id===$f['target'] : $invoices[0]->plan_version_id===$f['base'],'issue/schedule stale pricing');
    report('issue_vs_schedule_'.$ordering,$results);
}
for($ordering=0;$ordering<2;$ordering++) {
    $f=fixture(); $f['change']=schedule($f)['id']; $results=workers($f,['issue','cancel'],$ordering);
    $invoices=renewals($f); $change=SubscriptionPlanChange::findOrFail($f['change']);
    assertState(count($invoices)===1,'issue/cancel duplicate invoice');
    assertState($change->status==='cancelled' ? $invoices[0]->plan_version_id===$f['base'] : $invoices[0]->plan_version_id===$f['target'],'issue/cancel stale pricing');
    report('issue_vs_cancel_'.$ordering,$results);
}
for($ordering=0;$ordering<2;$ordering++) {
    $f=paidFixture(); $results=workers($f,['verify','lifecycle'],$ordering);
    atBoundary($f); app(SubscriptionLifecycleService::class)->evaluate($f['sub'],CarbonImmutable::now());
    $sub=BusinessSubscription::findOrFail($f['sub']);
    assertState($sub->plan_version_id===$f['target'],'verify/lifecycle did not activate target');
    assertState(\App\Models\SubscriptionPaymentAllocation::query()->where('subscription_invoice_id',$f['renewal'])->count()===1,'duplicate allocation');
    assertState(\App\Models\SubscriptionAuditRecord::query()->where('business_subscription_id',$f['sub'])->where('event_type','subscription_plan_change_applied')->count()===1,'duplicate activation audit');
    report('verify_vs_lifecycle_'.$ordering,$results);
}
$f=paidFixture(); atBoundary($f); app(SubscriptionPaymentService::class)->verify($f['payment'],[['invoice_id'=>$f['renewal'],'amount_minor'=>$f['amount']]],$f['admin']);
$results=workers($f,['lifecycle','lifecycle'],0);
assertState(SubscriptionPlanChange::findOrFail($f['change'])->status==='applied','simultaneous lifecycle failed');
assertState(\App\Models\SubscriptionAuditRecord::query()->where('business_subscription_id',$f['sub'])->where('event_type','subscription_plan_change_applied')->count()===1,'duplicate simultaneous activation');
report('lifecycle_vs_lifecycle',$results);
for($ordering=0;$ordering<2;$ordering++) {
    $f=paidFixture(2); atBoundary($f); app(SubscriptionPaymentService::class)->verify($f['payment'],[['invoice_id'=>$f['renewal'],'amount_minor'=>$f['amount']]],$f['admin']);
    foreach(range(1,2) as $i) BusinessMember::create(['business_id'=>$f['business'],'user_id'=>User::create(['name'=>'Staff','email'=>'d203-existing-'.Str::random(10).'@example.test','password'=>'test'])->id,'role'=>'operator','is_active'=>true]);
    $results=workers($f,['lifecycle','staff'],$ordering);
    $sub=BusinessSubscription::findOrFail($f['sub']); $count=BusinessMember::query()->where('business_id',$f['business'])->where('is_active',true)->count();
    assertState($sub->plan_version_id===$f['target'] && in_array($count,[2,3],true),'downgrade/staff invalid state');
    assertState($count===3 ? resultOk($results[1]) : !resultOk($results[1]),'downgrade/staff outcome mismatch');
    report('downgrade_vs_staff_'.$ordering,$results);
}
echo "ALL_APPLICATION_SCENARIOS_PASS\n";
