<?php

namespace Tests\PostgresConcurrency;

use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Domain\WhatsApp\Services\MetaBillingStatusRecorder;
use App\Models\Business;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use App\Models\WhatsAppRateVersion;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 5 on real PostgreSQL: parallel webhook retries of the same Meta statuses are stored once and counted once, the free
 * allowance boundary (1,000th / 1,001st) and the month boundary hold at the default limit, concurrent ownership writers for
 * one number serialize, and none of it ever touches a wallet.
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresWhatsAppMeteringTest
 *
 * The suites share one database without refresh: every number, WABA and business is unique to the run, the rate card uses a
 * market (880) and period (2024) no other suite writes, and it is created with firstOrCreate so reruns reuse it.
 */
class PostgresWhatsAppMeteringTest extends TestCase
{
    private const MARKET = '880';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('whatsapp_rate_versions'), 'Run the migrations on the disposable database first.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        WhatsAppRateVersion::query()->firstOrCreate(
            ['market' => self::MARKET, 'category' => 'utility', 'effective_from' => '2024-01-01 00:00:00'],
            ['currency' => 'PKR', 'rate' => '2.718281828459', 'source_reference' => 'pg-whatsapp-metering-test', 'recorded_by_id' => (string) $this->admin->id, 'created_at' => now()],
        );
    }

    public function test_parallel_retries_of_the_same_statuses_are_stored_once_counted_once_and_never_debit_a_wallet(): void
    {
        [$business, $connection, $number] = $this->restaurant();
        $this->owner($business, $number, WhatsAppNumberBillingOwner::OWNER_ORDERPILOT);
        $statuses = [];
        foreach (range(1, 60) as $n) {
            $id = "wamid.pg.{$number}.{$n}";
            $at = Carbon::parse('2024-03-10 08:00:00')->addMinutes($n)->timestamp;
            $pricing = ['billable' => $n % 3 !== 0, 'pricing_model' => 'PMP', 'category' => $n % 3 === 0 ? 'service' : 'utility', 'type' => $n % 3 === 0 ? 'free_customer_service' : 'regular'];
            array_push($statuses,
                ['id' => $id, 'status' => 'sent', 'timestamp' => (string) ($at - 5), 'recipient_id' => '8801712345678', 'pricing' => $pricing],
                ['id' => $id, 'status' => 'delivered', 'timestamp' => (string) $at, 'recipient_id' => '8801712345678', 'pricing' => $pricing],
                ['id' => $id, 'status' => 'read', 'timestamp' => (string) ($at + 30), 'recipient_id' => '8801712345678'],
            );
        }
        $walletRows = WalletTransaction::withoutGlobalScopes()->count();

        // Six webhook deliveries of the same batch at once, each in a different order (Meta retries are unordered).
        $files = [];
        foreach ([$statuses, array_reverse($statuses)] as $i => $batch) {
            $files[$i] = tempnam(sys_get_temp_dir(), 'pgwa');
            file_put_contents($files[$i], json_encode($batch, JSON_THROW_ON_ERROR));
        }
        $jobs = array_map(fn (int $w) => ['action' => 'record_meta_statuses', 'connection_id' => (string) $connection->id, 'phone_number_id' => $number,
            'statuses_file' => $files[$w % 2]], range(1, 6));
        try {
            $results = $this->workers($jobs);
        } finally {
            array_map('unlink', $files);
        }

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $recorded = collect($results)->sum(fn (array $r) => $r['result']['outcomes']['captured'] ?? 0);
        $this->assertSame(180, $recorded, 'each status inserted by exactly one worker across all retries');
        $this->assertSame(180, WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('phone_number_id', $number)->count());

        $row = $this->ledger($business, '2024-03-01 00:00:00', '2024-04-01 00:00:00');
        $n = $row['numbers'][0];
        $this->assertSame([60, 40, 20, 0], [$n['delivered'], $n['billable'], $n['free'], $n['unknown_pricing']], 'each message counted once');
        $this->assertSame(['880'], [WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('phone_number_id', $number)->distinct()->value('recipient_country_code')]);
        $exact = DB::selectOne("SELECT (COUNT(DISTINCT provider_message_id) * 2.718281828459::numeric)::text AS pkr FROM whatsapp_message_billing_events WHERE phone_number_id = ? AND status = 'delivered' AND billable = true", [$number])->pkr;
        $this->assertSame(DecimalMath::normalize($exact), DecimalMath::normalize($row['orderpilot_borne']['estimated_pkr']), 'bcmath estimate = PostgreSQL numeric product');

        $this->assertSame($walletRows, WalletTransaction::withoutGlobalScopes()->count(), 'Meta usage never creates a wallet transaction');
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);
    }

    public function test_the_allowance_boundary_and_month_boundary_hold_at_the_default_limit(): void
    {
        $this->assertSame(1000, app(WhatsAppUsageLedger::class)->allowancePerNumberMonth(), 'the default limit this test is about');
        [$business, $connection, $number] = $this->restaurant();
        $start = Carbon::parse('2024-05-01 00:00:00');
        $rows = [];
        foreach (range(1, 1001) as $i) { // Meta: first 1,000 service messages free, the 1,001st billable
            $rows[] = $this->fact($business, $connection, $number, "svc-{$i}", $start->copy()->addSeconds($i * 2000), 'service', $i > 1000, $i > 1000 ? 'regular' : 'free_customer_service');
        }
        $rows[] = $this->fact($business, $connection, $number, 'svc-last-second', Carbon::parse('2024-05-31 23:59:59'), 'service', true, 'regular');
        $rows[] = $this->fact($business, $connection, $number, 'svc-june', Carbon::parse('2024-06-01 00:00:00'), 'service', false, 'free_customer_service');
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('whatsapp_message_billing_events')->insert($chunk);
        }

        $may = $this->ledger($business, '2024-05-01 00:00:00', '2024-06-01 00:00:00')['numbers'][0];
        // evidence_complete depends on the oldest row in this shared database (other suites write too), so it is not asserted here.
        $this->assertSame(['allowance_limit' => 1000, 'service_delivered' => 1002, 'allowance_used' => 1000, 'allowance_remaining' => 0], array_diff_key($may['months']['2024-05'], ['evidence_complete' => true]));
        $this->assertSame([1002, 1000, 2], [$may['delivered'], $may['free'], $may['billable']]);
        $this->assertSame(['billable_within_free_allowance' => 0, 'free_beyond_allowance' => 0], $may['mismatches'], 'the 1,000th is free and the 1,001st billable, as Meta reported');

        $june = $this->ledger($business, '2024-06-01 00:00:00', '2024-07-01 00:00:00')['numbers'][0];
        $this->assertSame([1, 1, 999], [$june['delivered'], $june['months']['2024-06']['allowance_used'], $june['months']['2024-06']['allowance_remaining']], 'a new month, a new allowance');
    }

    public function test_parallel_owner_changes_for_one_number_produce_one_record_per_instant(): void
    {
        [$business, , $number] = $this->restaurant();
        $at = now()->addDay()->startOfSecond()->toDateTimeString();
        $jobs = array_map(fn (int $n) => ['action' => 'set_whatsapp_owner', 'business_id' => (string) $business->id, 'phone_number_id' => $number,
            'owner' => $n % 2 === 0 ? 'orderpilot' : 'restaurant_direct', 'effective_from' => $at, 'admin_id' => (string) $this->admin->id], range(1, 6));

        $results = collect($this->workers($jobs));

        $this->assertCount(1, $results->where('ok', true), json_encode($results));
        $this->assertTrue($results->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'WHATSAPP_BILLING_OWNER_NOT_LATER')), json_encode($results));
        $this->assertSame(1, WhatsAppNumberBillingOwner::query()->where('phone_number_id', $number)->count());
    }

    /**
     * Review fix 3: parallel deliveries of the same `delivered` status, some without pricing and some with it. Richer evidence
     * is kept (one priced row per message), identical retries collapse, at most two rows per message and status, and every
     * message is still counted exactly once and classified from the priced evidence.
     */
    public function test_parallel_bare_and_priced_events_of_one_status_keep_the_richer_evidence_and_count_once(): void
    {
        [$business, $connection, $number] = $this->restaurant();
        $bare = [];
        $priced = [];
        foreach (range(1, 30) as $n) {
            $id = "wamid.pg.enrich.{$number}.{$n}";
            $at = (string) Carbon::parse('2024-08-10 08:00:00')->addMinutes($n)->timestamp;
            $bare[] = ['id' => $id, 'status' => 'delivered', 'timestamp' => $at, 'recipient_id' => '8801712345678'];
            $priced[] = ['id' => $id, 'status' => 'delivered', 'timestamp' => $at, 'recipient_id' => '8801712345678',
                'pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'regular']];
        }
        $files = [];
        foreach ([$bare, $priced] as $i => $batch) {
            $files[$i] = tempnam(sys_get_temp_dir(), 'pgwa');
            file_put_contents($files[$i], json_encode($batch, JSON_THROW_ON_ERROR));
        }
        $jobs = array_map(fn (int $w) => ['action' => 'record_meta_statuses', 'connection_id' => (string) $connection->id, 'phone_number_id' => $number,
            'statuses_file' => $files[$w % 2]], range(1, 6));
        try {
            $results = $this->workers($jobs);
        } finally {
            array_map('unlink', $files);
        }

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $rows = DB::table('whatsapp_message_billing_events')->where('phone_number_id', $number)->get();
        $stored = collect($results)->sum(fn (array $r) => ($r['result']['outcomes']['captured'] ?? 0) + ($r['result']['outcomes']['enriched'] ?? 0));
        $this->assertSame($rows->count(), $stored, 'every stored row was reported as stored by exactly one worker');
        foreach ($rows->groupBy('provider_message_id') as $messageId => $variants) {
            $this->assertLessThanOrEqual(2, $variants->count(), $messageId);
            $this->assertSame(1, $variants->where('billable', true)->count(), "{$messageId}: the priced evidence is stored exactly once");
        }
        $this->assertTrue($rows->every(fn ($r) => $r->evidence_hash === WhatsAppMessageBillingEvent::evidenceHash((array) $r)), 'fingerprints are stable on raw PostgreSQL rows');

        $n = $this->ledger($business, '2024-08-01 00:00:00', '2024-09-01 00:00:00')['numbers'][0];
        $this->assertSame([30, 30, 0, 0, 0], [$n['delivered'], $n['billable'], $n['unknown_pricing'], $n['conflicting_pricing'], $n['evidence']['conflicting_messages']]);
    }

    /**
     * Final review P1: six workers each send a DISTINCT evidence variant of the same `delivered` status for 20 messages at
     * once. Writers of one (business, message, status) are serialized, so exactly MAX_VARIANTS rows exist per message (never
     * more), exactly one worker captures each message first, and every message is counted once.
     */
    public function test_parallel_distinct_variants_never_exceed_the_variant_limit(): void
    {
        [$business, $connection, $number] = $this->restaurant();
        $files = [];
        foreach (range(0, 5) as $w) {
            $batch = [];
            foreach (range(1, 20) as $n) {
                $at = Carbon::parse('2024-09-10 08:00:00')->addMinutes($n);
                // Each worker's provider timestamp differs by a second: a distinct fingerprint and a new value for the union.
                $batch[] = ['id' => "wamid.pg.limit.{$number}.{$n}", 'status' => 'delivered', 'timestamp' => (string) ($at->timestamp + $w), 'recipient_id' => '8801712345678',
                    'pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'regular']];
            }
            $files[$w] = tempnam(sys_get_temp_dir(), 'pgwa');
            file_put_contents($files[$w], json_encode($batch, JSON_THROW_ON_ERROR));
        }
        $jobs = array_map(fn (int $w) => ['action' => 'record_meta_statuses', 'connection_id' => (string) $connection->id, 'phone_number_id' => $number,
            'statuses_file' => $files[$w]], range(0, 5));
        try {
            $results = $this->workers($jobs);
        } finally {
            array_map('unlink', $files);
        }

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $outcomes = collect($results)->reduce(function (array $c, array $r) {
            foreach ($r['result']['outcomes'] as $k => $v) {
                $c[$k] = ($c[$k] ?? 0) + $v;
            }

            return $c;
        }, []);
        ksort($outcomes);
        $this->assertSame(['captured' => 20, 'enriched' => 80, 'variant_limit' => 20], $outcomes, 'per message: 1 captured, 4 enriched, 1 refused');
        $perMessage = DB::table('whatsapp_message_billing_events')->where('phone_number_id', $number)->selectRaw('provider_message_id, COUNT(*) AS n')
            ->groupBy('provider_message_id')->pluck('n', 'provider_message_id')->map(fn ($n) => (int) $n)->unique()->values()->all();
        $this->assertSame([MetaBillingStatusRecorder::MAX_VARIANTS], $perMessage, 'exactly MAX_VARIANTS rows for every message, never more');

        $n = $this->ledger($business, '2024-09-01 00:00:00', '2024-10-01 00:00:00')['numbers'][0];
        $this->assertSame([20, 20, 0], [$n['delivered'], $n['billable'], $n['evidence']['conflicting_messages']], 'every message counted once');
    }

    // --------------------------------------------------------------------------------------------------------------

    /** @return array{0: Business, 1: WhatsAppConnection, 2: string} */
    private function restaurant(): array
    {
        $business = Business::create([
            'name' => 'PG WA Meter '.uniqid(), 'slug' => 'pg-wa-meter-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $number = 'pgpn-'.Str::lower(Str::random(12));
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id, 'session_id' => 'pg-'.$number, 'transport' => 'meta_cloud', 'meta_waba_id' => 'pgwaba-'.Str::lower(Str::random(12)),
            'meta_phone_number_id' => $number, 'phone_number_id' => $number, 'status' => 'connected',
        ]);

        return [$business, $connection, $number];
    }

    private function owner(Business $business, string $number, string $owner): void
    {
        WhatsAppNumberBillingOwner::query()->create([
            'phone_number_id' => $number, 'business_id' => $business->id, 'owner' => $owner, 'effective_from' => '2024-01-01 00:00:00',
            'reason' => 'PG fixture', 'set_by_id' => (string) $this->admin->id, 'created_at' => '2024-01-01 00:00:00',
        ]);
    }

    /** @return array<string, mixed> */
    private function fact(Business $business, WhatsAppConnection $connection, string $number, string $id, Carbon $at, string $category, bool $billable, string $type): array
    {
        $row = [
            'id' => (string) Str::uuid(), 'business_id' => (string) $business->id, 'whatsapp_connection_id' => (string) $connection->id, 'phone_number_id' => $number,
            'provider_message_id' => $id, 'status' => 'delivered', 'provider_status_at' => $at, 'billable' => $billable, 'pricing_model' => 'PMP',
            'pricing_category' => $category, 'pricing_type' => $type, 'recipient_country_code' => self::MARKET, 'capture_version' => WhatsAppMessageBillingEvent::CAPTURE_VERSION,
            'received_at' => $at,
        ];

        return $row + ['evidence_hash' => WhatsAppMessageBillingEvent::evidenceHash($row)];
    }

    /** @return array<string, mixed> */
    private function ledger(Business $business, string $start, string $end): array
    {
        return app(WhatsAppUsageLedger::class)->summarize(Carbon::parse($start), Carbon::parse($end), (string) $business->id)[(string) $business->id];
    }

    /** @param  list<array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'wameter-'.str_replace('-', '', (string) Str::uuid());
        $count = count($jobs);
        $processes = [];
        $pipesByProcess = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/wallet_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) $count];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = $process;
            $pipesByProcess[] = $pipes;
        }
        $results = [];
        foreach ($processes as $index => $process) {
            $stdout = stream_get_contents($pipesByProcess[$index][1]);
            $stderr = stream_get_contents($pipesByProcess[$index][2]);
            fclose($pipesByProcess[$index][1]);
            fclose($pipesByProcess[$index][2]);
            $exit = proc_close($process);
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true);
        }
        DB::table('wallet_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }
}
