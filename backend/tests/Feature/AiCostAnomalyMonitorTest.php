<?php

namespace Tests\Feature;

use App\Domain\Agent\BotAlertService;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Monitoring\AiCostAnomalyMonitor;
use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\CommercialBilling\Contribution\AiProviderCostLedger;
use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * INTERNAL, read-only AI cost anomaly monitoring. These tests pin what it detects, what it must NOT report (false-positive
 * protections), that it only reads, that unresolved cost is never turned into an amount, and that it is wired ONLY into the
 * scheduled alert service — never into the AI request path.
 */
class AiCostAnomalyMonitorTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->now = CarbonImmutable::parse('2026-12-10 12:00:00');
        config(['alerts.enabled' => true, 'alerts.emails' => 'owner@example.com', 'alerts.ai_cost.enabled' => true]);
    }

    // ---- detection -------------------------------------------------------------------------------------------------------

    public function test_a_quiet_system_reports_nothing(): void
    {
        $this->assertSame([], $this->monitor()->problems($this->now));
        $business = $this->business('Quiet');
        $this->history($business);                      // normal past, nothing unusual in the window
        $this->calls($business, 25, '1.00', $this->now->subMinutes(20));

        $this->assertSame([], $this->monitor()->problems($this->now));
    }

    public function test_a_cost_spike_against_the_restaurants_own_history_is_reported_with_an_honest_estimate_label(): void
    {
        $business = $this->business('Spiky Kitchen');
        $this->history($business);                      // busiest past hour: PKR 10.00
        $this->calls($business, 30, '4.00', $this->now->subMinutes(20));   // PKR 120.00 in the window (12x)

        $problems = $this->monitor()->problems($this->now);

        $this->assertSame(['ai_cost_spike:'.$business->id], array_keys($problems));
        $message = $problems['ai_cost_spike:'.$business->id];
        $this->assertStringContainsString('Spiky Kitchen', $message);
        $this->assertStringContainsString('120.00', $message);
        $this->assertStringContainsString('10.00', $message);
        $this->assertStringContainsString('not an invoice', $message);
        $this->assertStringContainsString('estimated', $message);
    }

    public function test_one_runaway_ai_run_is_reported_as_a_notice_that_changes_nothing(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $business = $fixture->business;
        $run = AiRun::create(['business_id' => $business->id, 'conversation_id' => $fixture->conversation->id, 'status' => 'running', 'created_at' => $this->now->subMinutes(10)]);
        $this->calls($business, 45, '0.10', $this->now->subMinutes(15), run: $run->id);

        $problems = $this->monitor()->problems($this->now);

        $this->assertArrayHasKey('ai_cost_run_loop:'.$run->id, $problems);
        $this->assertStringContainsString('nothing was stopped', $problems['ai_cost_run_loop:'.$run->id]);
        $this->assertStringContainsString($business->name, $problems['ai_cost_run_loop:'.$run->id]);
    }

    public function test_a_large_share_of_unresolved_calls_is_reported_and_never_counted_as_money(): void
    {
        $business = $this->business('Unpriced Kitchen');
        $this->calls($business, 12, '1.00', $this->now->subHours(3));                                            // resolved
        $this->calls($business, 20, null, $this->now->subHours(2), costStatus: 'unpriced');                       // cost unknown
        $this->calls($business, 4, null, $this->now->subHours(2), metering: AiProviderCall::METERING_STATE_INCOMPLETE, costStatus: 'pending');

        $problems = $this->monitor()->problems($this->now);

        $this->assertSame(['ai_cost_unresolved'], array_keys($problems));
        $this->assertStringContainsString('24 of 36', $problems['ai_cost_unresolved']);
        $this->assertStringContainsString('unknown, not zero', $problems['ai_cost_unresolved']);
        $this->assertDoesNotMatchRegularExpression('/PKR\s*[0-9]|Rs\.?\s*[0-9]/', $problems['ai_cost_unresolved'], 'no amount is invented for unresolved calls');
    }

    // ---- false-positive protections --------------------------------------------------------------------------------------

    public function test_a_new_restaurant_without_history_is_never_judged(): void
    {
        $business = $this->business('Brand New');
        $this->history($business, hours: 5);             // fewer than the 24 distinct hours needed
        $this->calls($business, 30, '40.00', $this->now->subMinutes(20));

        $this->assertSame([], $this->monitor()->problems($this->now));
    }

    public function test_too_few_calls_or_a_modest_increase_is_not_a_spike(): void
    {
        $business = $this->business('Normalish');
        $this->history($business);                                         // busiest hour PKR 10
        $this->calls($business, 10, '9.00', $this->now->subMinutes(20));    // PKR 90 but only 10 calls: noise
        $this->assertSame([], $this->monitor()->problems($this->now));

        $other = $this->business('Busier Day');
        $this->history($other);
        $this->calls($other, 25, '1.80', $this->now->subMinutes(20));       // PKR 45 = 4.5x < 5x
        $this->assertSame([], $this->monitor()->problems($this->now));
    }

    public function test_unresolved_calls_in_the_window_never_create_a_spike_and_are_disclosed_when_one_exists(): void
    {
        $business = $this->business('Mixed');
        $this->history($business);
        $this->calls($business, 25, '0.50', $this->now->subMinutes(20));                                      // PKR 12.50 resolved (1.25x)
        $this->calls($business, 40, null, $this->now->subMinutes(20), costStatus: 'unpriced');
        $this->assertArrayNotHasKey('ai_cost_spike:'.$business->id, $this->monitor()->problems($this->now), 'unknown cost is not summed into a spike');

        $this->calls($business, 30, '4.00', $this->now->subMinutes(10));                                      // now a real spike
        $message = $this->monitor()->problems($this->now)['ai_cost_spike:'.$business->id];
        $this->assertStringContainsString('40 more call(s)', $message);
        $this->assertStringContainsString('NOT included', $message);
    }

    public function test_byok_and_no_usage_calls_are_not_orderpilots_cost_or_gap(): void
    {
        $byok = $this->business('Own Key');
        $this->history($byok);
        $this->calls($byok, 40, '50.00', $this->now->subMinutes(20), mode: 'business_api');                  // restaurant pays its own provider
        $this->calls($byok, 30, null, $this->now->subHours(2), mode: 'business_api', costStatus: 'unpriced');
        $this->calls($byok, 30, '0.00', $this->now->subHours(2), costStatus: 'no_usage');                     // a genuine zero

        $this->assertSame([], $this->monitor()->problems($this->now));
    }

    public function test_calls_younger_than_the_grace_are_not_yet_unresolved(): void
    {
        $business = $this->business('Fresh');
        $this->calls($business, 40, null, $this->now->subMinutes(10), costStatus: 'pending');                // financialization has not run yet

        $this->assertArrayNotHasKey('ai_cost_unresolved', $this->monitor()->problems($this->now));
        $this->assertArrayHasKey('ai_cost_unresolved', $this->monitor()->problems($this->now->addHour()), 'the same calls are a gap once they are old enough');
    }

    public function test_a_few_unresolved_calls_do_not_trip_the_alert(): void
    {
        $business = $this->business('Almost');
        $this->calls($business, 100, '1.00', $this->now->subHours(3));
        $this->calls($business, 5, null, $this->now->subHours(3), costStatus: 'unpriced');                    // 4.8%

        $this->assertSame([], $this->monitor()->problems($this->now));
    }

    public function test_it_can_be_switched_off_without_affecting_anything_else(): void
    {
        $business = $this->business('Spiky');
        $this->history($business);
        $this->calls($business, 30, '4.00', $this->now->subMinutes(20));
        config(['alerts.ai_cost.enabled' => false]);

        $this->assertSame([], $this->monitor()->problems($this->now));
    }

    public function test_the_sql_classification_matches_the_contribution_ledgers_for_every_kind_of_call(): void
    {
        $business = $this->business('Parity');
        // [metering_state, cost_status, usd, pkr] — every combination the ledger distinguishes, with different multiplicities.
        $kinds = [
            [1, 'finalized', 'calculated', '0.01', '2.80'],   // resolved
            [7, 'finalized', 'calculated', '0.01', null],     // unconverted
            [5, 'finalized', 'calculated', null, null],       // unpriced (no USD)
            [4, 'finalized', 'unpriced', null, null],         // unpriced
            [3, 'finalized', 'pending', null, null],            // unpriced (not yet priced)
            [6, 'finalized', 'no_usage', '0', '0'],           // a genuine zero: neither resolved nor a gap
            [2, 'incomplete', 'calculated', '0.01', '2.80'],  // metering incomplete
            [2, 'prepared', 'no_usage', null, null],          // metering incomplete (before the no_usage rule)
        ];
        $at = $this->now->subHours(5);
        foreach ($kinds as $i => [$n, $metering, $status, $usd, $pkr]) {
            for ($k = 0; $k < $n; $k++) {
                DB::table('ai_provider_calls')->insert([
                    'id' => (string) Str::uuid(), 'business_id' => $business->id, 'provider' => 'gemini', 'call_type' => 'generate_content', 'provider_mode' => 'managed',
                    'requested_model' => 'm', 'status' => 'success', 'metering_state' => $metering, 'cost_status' => $status, 'provider_cost_usd' => $usd, 'provider_cost_pkr' => $pkr,
                    'financial_status' => 'pending', 'started_at' => $at->subSeconds($i * 100 + $k)->toDateTimeString(), 'created_at' => $at->toDateTimeString(), 'updated_at' => $at->toDateTimeString(),
                ]);
            }
        }
        $ledger = app(AiProviderCostLedger::class);
        $counted = 0;
        $gaps = 0;
        foreach (AiProviderCall::withoutGlobalScopes()->where('business_id', $business->id)->get() as $call) {
            $bucket = $ledger->bucketOf($call);
            if ($bucket === 'no_usage') {
                continue;
            }
            $counted++;
            $gaps += in_array($bucket, ['unconverted', 'unpriced', 'metering_incomplete'], true) ? 1 : 0;
        }

        $message = $this->monitor()->problems($this->now)['ai_cost_unresolved'];

        $this->assertStringContainsString("{$gaps} of {$counted} managed AI calls", $message, 'the SQL tally equals the ledger own classification');

        // The baseline's resolved hourly cost equals the ledger's resolved sum for the same hour.
        $expectedResolved = '0';
        foreach (AiProviderCall::withoutGlobalScopes()->where('business_id', $business->id)->get() as $call) {
            if ($ledger->bucketOf($call) === 'resolved') {
                $expectedResolved = DecimalMath::add($expectedResolved, (string) $call->provider_cost_pkr);
            }
        }
        $method = new \ReflectionMethod(AiCostAnomalyMonitor::class, 'baselines');
        $method->setAccessible(true);
        $baselines = $method->invoke($this->monitor(), [(string) $business->id], $this->now->subMinutes(60), $this->now, ['baseline_days' => 7, 'min_baseline_hours' => 1]);
        $this->assertArrayHasKey((string) $business->id, $baselines);
        // All of these calls started within about 1,000 s, i.e. one or two clock hours: the busiest hour is at most the ledger's total.
        $peak = $baselines[(string) $business->id]['peak_hour_pkr'];
        $this->assertTrue(bccomp($peak, $expectedResolved, 12) <= 0 && bccomp($peak, '0', 12) > 0);
    }

    // ---- review fix 1: canonical ledger attribution (started_at, else created_at) and legacy metering ------------------------

    public function test_calls_without_started_at_are_attributed_by_created_at_exactly_as_the_ledger_does(): void
    {
        $business = $this->business('Legacy Clock');
        $this->history($business);
        // 30 historical calls with NO started_at (metering state is the column default 'finalized'), created inside the window: PKR 120 resolved.
        $this->calls($business, 30, '4.00', $this->now->subMinutes(20), withoutStartedAt: true);

        $this->assertArrayHasKey('ai_cost_spike:'.$business->id, $this->monitor()->problems($this->now), 'a legacy call is attributed to its created_at, as the contribution ledger does');

        // The same instant, compared with the ledger's own period attribution.
        $ledger = app(AiProviderCostLedger::class);
        $summary = $ledger->summarize($this->now->subMinutes(60), $this->now, (string) $business->id);
        $this->assertSame(30, $summary[(string) $business->id]['resolved']['calls'], 'the ledger puts the same 30 legacy calls in this period');
    }

    public function test_started_at_wins_over_created_at_and_calls_outside_the_period_are_not_counted(): void
    {
        $business = $this->business('Attribution');
        $this->history($business);
        // started_at inside the window, created_at long before (the ledger attributes by started_at): counted.
        $this->calls($business, 30, '4.00', $this->now->subDays(1), startedAt: $this->now->subMinutes(20));
        $this->assertArrayHasKey('ai_cost_spike:'.$business->id, $this->monitor()->problems($this->now));

        $other = $this->business('Outside');
        $this->history($other);
        // created_at inside the window but started_at long before: NOT in the window (started_at wins) — and no started_at null fallback applies.
        $this->calls($other, 30, '4.00', $this->now->subMinutes(20), startedAt: $this->now->subDays(1));
        $this->assertArrayNotHasKey('ai_cost_spike:'.$other->id, $this->monitor()->problems($this->now));
    }

    public function test_legacy_finalized_rows_without_started_at_keep_ledger_semantics_for_zero_usage_and_unpriced_calls(): void
    {
        // The column is NOT NULL with default 'finalized' (migration 2026_09_25_000009 backfilled every historical row); the model's accessor
        // additionally reads a missing value as finalized. The monitor must agree with both.
        $this->assertSame(AiProviderCall::METERING_STATE_FINALIZED, (new AiProviderCall)->metering_state);

        $business = $this->business('Legacy Metering');
        $at = $this->now->subHours(5);
        $this->calls($business, 10, '1.00', $at, withoutStartedAt: true);                                   // resolved
        $this->calls($business, 30, '0.00', $at->subMinutes(30), costStatus: 'no_usage', withoutStartedAt: true);   // genuine zero: not counted
        $this->calls($business, 12, null, $at->subHour(), costStatus: 'unpriced', withoutStartedAt: true);  // unpriced: a gap

        $message = $this->monitor()->problems($this->now)['ai_cost_unresolved'];

        $this->assertStringContainsString('12 of 22 managed AI calls', $message, '30 legacy zero-usage calls neither count nor hide the 12 unpriced ones');
    }

    // ---- review fix 2: the cap applies to anomalies, not to the biggest spenders ------------------------------------------------

    public function test_a_small_restaurant_with_a_genuine_spike_is_found_behind_five_larger_stable_ones(): void
    {
        foreach (range(1, 5) as $i) {
            $big = $this->business("Big Stable {$i}");
            $this->history($big, hours: 30, now: $this->now, pkrPerHour: '500.00');
            $this->calls($big, 300, '2.00', $this->now->subMinutes(20));                // PKR 600 in the window vs a PKR 500 peak: normal
        }
        $small = $this->business('Small Spiker');
        $this->history($small);                                                           // PKR 10 peak
        $this->calls($small, 25, '8.00', $this->now->subMinutes(20));                    // PKR 200 = 20x

        $problems = $this->monitor()->problems($this->now);

        $this->assertSame(['ai_cost_spike:'.$small->id], array_keys($problems), 'the five larger restaurants spend normally; only the real spike is reported');
        $this->assertStringContainsString('Small Spiker', $problems['ai_cost_spike:'.$small->id]);
    }

    public function test_the_display_cap_applies_after_the_anomalies_are_found_worst_first_with_an_overflow_notice(): void
    {
        $ids = [];
        foreach (range(1, 8) as $i) {
            $business = $this->business("Spiking {$i}");
            $this->history($business);                                                    // PKR 10 peak
            $this->calls($business, 25, (string) (2 + $i).'.00', $this->now->subMinutes(20));   // 6x ... 20x (higher i = worse)
            $ids[$i] = $business->id;
        }

        $problems = $this->monitor()->problems($this->now);

        $spikes = array_values(array_filter(array_keys($problems), fn ($k) => str_starts_with($k, 'ai_cost_spike:')));
        $this->assertCount(5, $spikes, 'at most five are listed');
        $this->assertSame(array_map(fn ($i) => 'ai_cost_spike:'.$ids[$i], [8, 7, 6, 5, 4]), $spikes, 'the five worst multiples of their own history are the ones listed');
        $this->assertArrayHasKey('ai_cost_spike_more', $problems);
        $this->assertStringContainsString('3 more restaurant(s)', $problems['ai_cost_spike_more']);
    }

    public function test_baselines_are_read_in_one_grouped_statement_not_one_per_restaurant(): void
    {
        foreach (range(1, 30) as $i) {
            $business = $this->business("Normal {$i}");
            $this->history($business);
            $this->calls($business, 25, '0.40', $this->now->subMinutes(20));            // PKR 10: at the peak, not a spike
        }
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $problems = $this->monitor()->problems($this->now);

        $this->assertSame([], $problems);
        $baselineReads = array_filter($statements, fn ($sql) => str_contains($sql, 'as "hourly"') || str_contains($sql, 'hourly'));
        $this->assertCount(1, $baselineReads, '30 candidates, one grouped baseline statement');
        $this->assertLessThanOrEqual(10, count($statements), 'bounded however many restaurants are candidates');
    }

    // ---- it only reads, and only from the alert path ----------------------------------------------------------------------

    public function test_monitoring_only_reads_the_ledger(): void
    {
        $business = $this->business('Reader');
        $this->history($business);
        $this->calls($business, 30, '4.00', $this->now->subMinutes(20));
        $this->calls($business, 30, null, $this->now->subHours(2), costStatus: 'unpriced');
        $before = [AiProviderCall::withoutGlobalScopes()->count(), DB::table('business_ai_settings')->count(), Message::withoutGlobalScopes()->count(), md5(json_encode(AiProviderCall::withoutGlobalScopes()->orderBy('id')->get()->toArray()))];

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower(ltrim($query->sql));
        });
        $this->monitor()->problems($this->now);

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', $sql, 'the monitor must only read: '.$sql);
        }
        $this->assertSame($before, [AiProviderCall::withoutGlobalScopes()->count(), DB::table('business_ai_settings')->count(), Message::withoutGlobalScopes()->count(), md5(json_encode(AiProviderCall::withoutGlobalScopes()->orderBy('id')->get()->toArray()))]);
        $this->assertLessThanOrEqual(12, count($statements), 'bounded work per run');
    }

    public function test_the_monitor_is_referenced_only_by_the_scheduled_alert_service_never_by_the_ai_request_path(): void
    {
        $users = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php' && str_contains(file_get_contents($file->getPathname()), 'AiCostAnomalyMonitor')) {
                $users[] = str_replace(['\\', app_path().'/'], ['/', ''], substr($file->getPathname(), strlen(app_path()) + 1));
            }
        }
        sort($users);

        $this->assertSame(['Domain/AI/Monitoring/AiCostAnomalyMonitor.php', 'Domain/Agent/BotAlertService.php'], $users);
    }

    // ---- integration with the existing alert email --------------------------------------------------------------------------

    public function test_the_alert_email_includes_the_ai_cost_notice_once_per_cooldown(): void
    {
        Mail::fake();
        $business = $this->business('Mailed');
        $this->history($business, now: CarbonImmutable::now());
        $this->calls($business, 30, '4.00', CarbonImmutable::now()->subMinutes(20));

        $first = app(BotAlertService::class)->notify();
        $second = app(BotAlertService::class)->notify();

        $this->assertContains('ai_cost_spike:'.$business->id, $first);
        $this->assertSame([], $second, 'the existing cooldown applies to AI cost notices too');
        Mail::assertSentCount(1);
    }

    public function test_a_monitoring_failure_never_hides_the_other_alerts(): void
    {
        $this->app->instance(AiCostAnomalyMonitor::class, new class(app(AiProviderCostLedger::class)) extends AiCostAnomalyMonitor
        {
            public function problems(?CarbonImmutable $now = null): array
            {
                throw new \RuntimeException('simulated monitoring failure');
            }
        });
        $this->stuckRun();

        $problems = app(BotAlertService::class)->problems();

        $this->assertArrayHasKey('bot_turns_stuck', $problems);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------------

    private function monitor(): AiCostAnomalyMonitor
    {
        return app(AiCostAnomalyMonitor::class);
    }

    private function business(string $name): Business
    {
        return Business::create(['name' => $name, 'slug' => str($name)->slug().'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
    }

    /** A normal past: 30 distinct hours (days 2-3 back), one call per hour costing PKR 10.00. */
    private function history(Business $business, int $hours = 30, ?CarbonImmutable $now = null, string $pkrPerHour = '10.00'): void
    {
        $now ??= $this->now;
        for ($i = 0; $i < $hours; $i++) {
            $this->calls($business, 1, $pkrPerHour, $now->subDays(2)->subHours($i), run: null);
        }
    }

    private function calls(Business $business, int $n, ?string $pkrEach, CarbonImmutable $at, ?string $run = null, string $mode = 'managed', string $costStatus = 'calculated', ?string $metering = AiProviderCall::METERING_STATE_FINALIZED, bool $withoutStartedAt = false, ?CarbonImmutable $startedAt = null): void
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $resolved = $costStatus === 'calculated' && $pkrEach !== null;
            $rows[] = [
                'id' => (string) Str::uuid(), 'business_id' => $business->id, 'ai_run_id' => $run, 'provider' => 'gemini', 'call_type' => 'generate_content',
                'provider_mode' => $mode, 'requested_model' => 'test-model', 'status' => 'success', 'metering_state' => $metering, 'cost_status' => $costStatus,
                'financial_status' => $resolved ? 'calculated' : 'pending',
                'provider_cost_usd' => $resolved ? bcdiv($pkrEach, '280', 12) : null, 'provider_cost_pkr' => $resolved ? $pkrEach : null,
                'started_at' => $withoutStartedAt ? null : ($startedAt ?? $at)->subSeconds($i)->toDateTimeString(), 'created_at' => $at->subSeconds($i)->toDateTimeString(), 'updated_at' => $at->toDateTimeString(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('ai_provider_calls')->insert($chunk);
        }
    }

    private function stuckRun(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $run = AiRun::create(['business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id, 'status' => 'running']);
        DB::table('ai_runs')->where('id', $run->id)->update(['created_at' => now()->subMinutes(30)]);
    }
}
