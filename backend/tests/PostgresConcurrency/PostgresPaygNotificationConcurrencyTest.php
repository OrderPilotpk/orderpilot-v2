<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Notifications\TrialNoticeDetector;
use App\Domain\CommercialBilling\Notifications\WalletNoticeDetector;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery;
use App\Models\CommercialNotificationEvent;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * B2 on real PostgreSQL: simultaneous recorders and scheduler passes create exactly one event with one snapshot and one set of
 * deliveries, a delivery is claimed and "sent" once, and observe-mode events are never delivered. The transport in the workers
 * only inserts a row into a throw-away table: nothing is ever sent. Mode/email are switched on only inside these processes.
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresPaygNotificationConcurrencyTest
 */
class PostgresPaygNotificationConcurrencyTest extends TestCase
{
    private const ON = ['commercial_billing.prepaid_enabled' => true, 'commercial_notifications.mode' => 'on', 'commercial_notifications.email_enabled' => true];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('commercial_notification_deliveries'), 'Run the migrations on the disposable database first.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
        if (! Schema::hasTable('notify_worker_sends')) {
            Schema::create('notify_worker_sends', function (Blueprint $table) {
                $table->uuid('delivery_id');
                $table->timestamp('at');
            });
        }
        config(self::ON);
    }

    public function test_eight_simultaneous_recorders_create_one_event_one_snapshot_and_one_set_of_deliveries(): void
    {
        [$business, $owner] = $this->restaurant();
        $job = ['action' => 'notify_record', 'business_id' => (string) $business->id, 'kind' => TrialNoticeDetector::D4, 'dedupe_key' => 'k-'.$business->id, 'trial_ends_at' => now()->addHours(60)->toIso8601String(), 'config' => self::ON];

        $results = collect($this->workers(array_fill(0, 8, $job)));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertCount(1, $results->pluck('result.event_id')->unique(), 'every worker sees the same event');
        $this->assertCount(1, $results->pluck('result.snapshot_hash')->unique(), 'every worker sees the same snapshot');
        $this->assertSame(1, CommercialNotificationEvent::query()->where('business_id', $business->id)->count());
        $this->assertEqualsCanonicalizing(['business', 'user:'.$owner->id], CommercialNotificationDelivery::query()->pluck('recipient_key')->all());
        $this->assertSame(2, CommercialNotificationDelivery::query()->count(), 'no duplicate deliveries');
    }

    public function test_simultaneous_scheduler_passes_send_each_due_email_once(): void
    {
        [$business, $owner] = $this->restaurant();
        $job = ['action' => 'notify_run', 'config' => self::ON];

        $results = collect($this->workers(array_fill(0, 6, $job)));
        // A pass that recorded the event a second after it started finds the delivery not yet due (its due time is the recording
        // second): the NEXT sweep sends it. Run a second round of simultaneous sweeps, as the scheduler would.
        $results = $results->merge($this->workers(array_fill(0, 6, $job)));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $event = CommercialNotificationEvent::query()->where('business_id', $business->id)->sole();
        $this->assertSame(TrialNoticeDetector::D4, $event->kind);
        $email = CommercialNotificationDelivery::query()->where('event_id', $event->id)->where('channel', 'email')->sole();
        $this->assertSame(CommercialNotificationDelivery::SENT, $email->status);
        $this->assertSame(1, (int) $email->attempts);
        $this->assertSame(1, DB::table('notify_worker_sends')->where('delivery_id', $email->id)->count(), 'claimed and sent exactly once');
        $this->assertSame(['business', 'user:'.$owner->id], CommercialNotificationDelivery::query()->where('event_id', $event->id)->orderBy('recipient_key')->pluck('recipient_key')->all());
    }

    public function test_observe_mode_passes_in_parallel_record_once_and_deliver_nothing(): void
    {
        [$business] = $this->restaurant();
        $observe = ['commercial_billing.prepaid_enabled' => true, 'commercial_notifications.mode' => 'observe', 'commercial_notifications.email_enabled' => true];

        $results = collect($this->workers(array_fill(0, 6, ['action' => 'notify_run', 'config' => $observe])));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $event = CommercialNotificationEvent::query()->where('business_id', $business->id)->sole();
        $this->assertSame('observe', $event->generation_mode);
        $this->assertSame(0, CommercialNotificationDelivery::query()->where('event_id', $event->id)->count());
    }

    public function test_parallel_wallet_detection_records_each_threshold_once_delivers_one_combined_notice_and_never_touches_the_ledger(): void
    {
        [$business, $owner] = $this->restaurant();
        $wallet = app(WalletService::class);
        $this->fund($business, 10_000);
        $source = (string) Str::uuid();
        $wallet->reserve((string) $business->id, 9_500, 'restaurant_order', $source, 'h-'.$source);
        $wallet->settle((string) $business->id, 'restaurant_order', $source, 9_500, 's-'.$source);   // one debit crossing 50 % AND 90 %
        $ledger = fn () => md5(json_encode([DB::table('wallet_transactions')->where('business_id', $business->id)->orderBy('id')->get(), DB::table('business_wallets')->where('business_id', $business->id)->first()]));
        $before = $ledger();
        $config = self::ON + ['commercial_notifications.wallet.enabled' => true];
        $job = ['action' => 'notify_run', 'config' => $config];

        $results = collect($this->workers(array_fill(0, 6, $job)))->merge($this->workers(array_fill(0, 6, $job)));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $events = CommercialNotificationEvent::query()->where('business_id', $business->id)->whereIn('kind', ['payg_wallet_spent_50', 'payg_wallet_spent_90'])->get()->keyBy('kind');
        $this->assertEqualsCanonicalizing(['payg_wallet_spent_50', 'payg_wallet_spent_90'], $events->keys()->all(), 'two logical events, each exactly once');
        $emails = CommercialNotificationDelivery::query()->whereIn('event_id', $events->pluck('id'))->where('channel', 'email')->where('recipient_user_id', $owner->id)->get();
        $this->assertCount(2, $emails, 'no duplicate delivery rows');
        $this->assertSame(1, DB::table('notify_worker_sends')->whereIn('delivery_id', $emails->pluck('id'))->count(), 'ONE combined email was sent');
        $this->assertSame(CommercialNotificationDelivery::SENT, $emails->firstWhere('event_id', $events['payg_wallet_spent_90']->id)->status);
        $this->assertSame('combined_notification', $emails->firstWhere('event_id', $events['payg_wallet_spent_50']->id)->suppression_reason);
        $this->assertSame($before, $ledger(), 'the wallet and its ledger are byte-identical after parallel detection');
        $this->assertTrue($wallet->verifyIntegrity((string) $business->id)['ok']);
    }

    public function test_the_json_filter_that_hides_combined_events_works_on_postgresql_before_the_limit(): void
    {
        [$business] = $this->restaurant();
        $rows = [];
        foreach (range(1, 60) as $i) {
            $rows[] = ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'kind' => 'payg_wallet_spent_50', 'dedupe_key' => 'h-'.$business->id.'-'.$i, 'generation_mode' => 'on',
                'facts' => json_encode(['combined_into' => 'payg_wallet_spent_90']), 'occurred_at' => now()->subMinutes($i), 'created_at' => now()];
        }
        $rows[] = ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'kind' => 'payg_trial_d2', 'dedupe_key' => 'v-'.$business->id, 'generation_mode' => 'on',
            'facts' => json_encode(['trial_ends_at' => now()->toIso8601String()]), 'occurred_at' => now()->subDays(30), 'created_at' => now()];
        DB::table('commercial_notification_events')->insert($rows);

        $listed = CommercialNotificationEvent::query()->where('business_id', $business->id)->where('generation_mode', 'on')
            ->whereNotIn('kind', WalletNoticeDetector::KINDS)->whereNull('facts->combined_into')->orderByDesc('occurred_at')->limit(50)->pluck('kind')->all();
        $combinedHidden = CommercialNotificationEvent::query()->where('business_id', $business->id)->whereNull('facts->combined_into')->pluck('kind')->all();

        $this->assertSame(['payg_trial_d2'], $listed);
        $this->assertSame(['payg_trial_d2'], $combinedHidden, 'the 60 combined events are excluded by the query itself');
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $unique = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$unique,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $admin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp);
    }

    public function test_parallel_access_detection_records_each_transition_once_sends_one_email_and_writes_no_access_or_wallet_rows(): void
    {
        $lifecycle = ['commercial_billing.prepaid_enabled' => true, 'commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => 72];
        config($lifecycle);
        $ends = now()->subDays(10)->startOfSecond();
        $business = Business::create([
            'name' => 'PG Access '.uniqid(), 'slug' => 'pg-access-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $business->forceFill(['trial_started_at' => $ends->copy()->subDays(14), 'trial_ends_at' => $ends])->save();
        app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $ends->copy()->subDays(14), $ends);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $transition = app(CommercialAccessLifecycle::class)->reconcile((string) $business->id, 'manual');
        $this->assertSame('grace', $transition?->to_state);
        $guarded = ['business_commercial_access_states', 'business_commercial_access_transitions', 'business_wallets', 'wallet_transactions', 'commercial_finance_incidents'];
        $hash = fn () => md5(json_encode(array_map(fn ($t) => DB::table($t)->where('business_id', $business->id)->get()->map(fn ($r) => json_encode($r))->sort()->values(), $guarded)));
        $before = $hash();
        $config = self::ON + $lifecycle + ['commercial_notifications.access.enabled' => true];
        $job = ['action' => 'notify_run', 'config' => $config];

        $results = collect($this->workers(array_fill(0, 6, $job)))->merge($this->workers(array_fill(0, 6, $job)));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $event = CommercialNotificationEvent::query()->where('business_id', $business->id)->where('kind', 'payg_access_grace')->sole();
        $this->assertSame((string) $transition->id, $event->dedupe_key, 'one event per transition id');
        $email = CommercialNotificationDelivery::query()->where('event_id', $event->id)->where('channel', 'email')->where('recipient_user_id', $owner->id)->sole();
        $this->assertSame(CommercialNotificationDelivery::SENT, $email->status);
        $this->assertSame(1, DB::table('notify_worker_sends')->where('delivery_id', $email->id)->count(), 'claimed and sent exactly once across the queue race');
        $this->assertSame($before, $hash(), 'no access state, transition, wallet or incident row was written');
    }

    public function test_parallel_meta_detection_records_each_threshold_once_sends_one_email_and_writes_no_billing_evidence(): void
    {
        $business = Business::create([
            'name' => 'PG Meta '.uniqid(), 'slug' => 'pg-meta-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        app(BillingModeService::class)->assignToNewBusiness($business);
        $waba = 'pgwaba-'.uniqid();
        $phone = 'pgpn-'.uniqid();
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => (string) $business->id, 'transport' => 'meta_cloud', 'meta_waba_id' => $waba,
            'meta_phone_number_id' => $phone, 'phone_number_id' => $phone, 'status' => 'connected']);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $admin = User::factory()->create(['is_superadmin' => true]);
        WhatsAppNumberBillingOwner::query()->create(['phone_number_id' => $phone, 'business_id' => $business->id, 'owner' => 'restaurant_direct',
            'effective_from' => now()->subDays(90), 'reason' => 'fixture', 'set_by_id' => (string) $admin->id, 'created_at' => now()->subDays(90)]);
        $at = now()->subMinutes(5)->startOfSecond()->toDateTimeString();
        $rows = [];
        foreach (range(0, 800) as $i) {                                  // i = 0 is the oldest retained evidence (a `sent` status: never usage)
            $row = ['business_id' => $business->id, 'phone_number_id' => $phone, 'provider_message_id' => 'pgm-'.$i, 'status' => $i === 0 ? 'sent' : 'delivered',
                'provider_status_at' => $i === 0 ? now()->subDays(60)->toDateTimeString() : $at, 'billable' => false, 'pricing_model' => 'PMP', 'pricing_category' => 'service',
                'pricing_type' => 'free_customer_service', 'recipient_country_code' => '92', 'capture_version' => 'v1', 'received_at' => $i === 0 ? now()->subDays(60)->toDateTimeString() : $at];
            $rows[] = $row + ['id' => (string) Str::uuid(), 'evidence_hash' => WhatsAppMessageBillingEvent::evidenceHash($row)];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('whatsapp_message_billing_events')->insert($chunk);
        }
        $guarded = ['whatsapp_message_billing_events', 'whatsapp_number_billing_owners', 'whatsapp_connections', 'business_wallets', 'wallet_transactions'];
        $hash = fn () => md5(json_encode(array_map(fn ($t) => DB::table($t)->where('business_id', $business->id)->get()->map(fn ($r) => json_encode($r))->sort()->values(), $guarded)));
        $before = $hash();
        $config = self::ON + ['commercial_notifications.meta.enabled' => true, 'commercial_notifications.meta.waba_timezones' => [$waba => 'Asia/Karachi'],
            'services.meta.billing_capture_enabled' => true, 'services.meta.free_service_messages_per_number_month' => 1000];
        $job = ['action' => 'notify_run', 'config' => $config];

        $results = collect($this->workers(array_fill(0, 6, $job)))->merge($this->workers(array_fill(0, 6, $job)));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $event = CommercialNotificationEvent::query()->where('business_id', $business->id)->where('kind', 'payg_meta_allowance_80')->sole();
        $this->assertSame([$phone, 800], [$event->facts['phone_number_id'], $event->facts['observed_service_messages']]);
        $email = CommercialNotificationDelivery::query()->where('event_id', $event->id)->where('channel', 'email')->where('recipient_user_id', $owner->id)->sole();
        $this->assertSame(CommercialNotificationDelivery::SENT, $email->status);
        $this->assertSame(1, DB::table('notify_worker_sends')->where('delivery_id', $email->id)->count(), 'one email across the race');
        $this->assertSame(0, CommercialNotificationEvent::query()->where('business_id', $business->id)->where('kind', 'payg_meta_allowance_100')->count());
        $this->assertSame($before, $hash(), 'billing evidence, ownership, connection and wallet rows are byte-identical');
    }

    /** @return array{0: Business, 1: User} an approved PAYG restaurant 60 h before its trial ends (a D-4 notice is due now) with one verified owner. */
    private function restaurant(): array
    {
        $business = Business::create([
            'name' => 'PG Notice '.uniqid(), 'slug' => 'pg-notice-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        app(BillingModeService::class)->assignToNewBusiness($business);
        $business->forceFill(['trial_started_at' => now()->subDays(12)->startOfSecond(), 'trial_ends_at' => now()->addHours(60)->startOfSecond()])->save();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$business->fresh(), $owner];
    }

    /** @param  list<array<string, mixed>>  $jobs @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'notify-'.str_replace('-', '', (string) Str::uuid());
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
