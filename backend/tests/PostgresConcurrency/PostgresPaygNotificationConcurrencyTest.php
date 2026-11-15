<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Notifications\TrialNoticeDetector;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery;
use App\Models\CommercialNotificationEvent;
use App\Models\User;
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
