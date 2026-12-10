<?php

namespace Tests\Feature\MonthlyPhase2\AiLimit;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Integration\AiDailyRunQuota;
use App\Domain\AI\Api\AiBillingApiService;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\CommercialBilling\Plans\LimitCatalog;
use App\Jobs\ProcessConversationMessage;
use App\Models\AiRun;
use App\Models\BusinessBillingMode;
use App\Models\BusinessCommercialModel;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePlanEntitlementSource;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/** The per-plan `ai_daily_runs` limit: metering, enforcement at the existing gate, reset, boundary behaviour and isolation. */
class AiDailyRunLimitTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.limits.conversation_messages', 0);
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function monthly(?int $planLimit): void
    {
        BusinessCommercialModel::create([
            'business_id' => $this->fixture->business->id, 'sequence' => 1, 'model' => 'monthly_subscription',
            'effective_from' => now()->subDay(), 'source' => 'test',
        ]);
        FakePlanEntitlementSource::bind(['ai_bot'], $planLimit === null ? [] : ['ai_daily_runs' => $planLimit]);
    }

    private function conversation(): Conversation
    {
        return $this->fixture->conversation->fresh();
    }

    private function counter(): int
    {
        return (int) DB::table('ai_daily_usage_counters')->where('business_id', $this->fixture->business->id)->sum('runs');
    }

    /** @return array{0: ?Message, 1: ScriptedLlm} */
    private function turn(string $text, ?ScriptedLlm $llm = null): array
    {
        $llm ??= new ScriptedLlm([ScriptedLlm::text('Bot answer.')]);
        $inbound = app(ConversationService::class)->simulateCustomerMessage($this->conversation(), $text);

        return $this->runJob($inbound, $llm);
    }

    /** @return array{0: ?Message, 1: ScriptedLlm} */
    private function runJob(Message $inbound, ScriptedLlm $llm): array
    {
        $this->app->instance(AiLlmClient::class, $llm);
        $engine = $this->createMock(ChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation()->id, $inbound->id))->handle($engine);

        $reply = Message::where('conversation_id', $inbound->conversation_id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->latest('created_at')->first();

        return [$reply, $llm];
    }

    public function test_the_limit_is_reached_at_n_with_the_existing_graceful_behaviour(): void
    {
        $this->monthly(2);

        $this->assertSame('Bot answer.', $this->turn('one')[0]->content);
        $this->assertSame('Bot answer.', $this->turn('two')[0]->content);
        [$third, $llm] = $this->turn('three');

        $this->assertSame('daily_budget_reached', $third->metadata['error_type']);
        $this->assertStringContainsString('automated assistant', $third->content);
        $this->assertSame([], $llm->requests, 'The provider is never called past the limit.');
        $this->assertSame('needs_attention', $this->conversation()->ai_status);
        $this->assertSame(2, AiRun::count());
        $this->assertSame(2, $this->counter());

        [$fourth] = $this->turn('four');
        $this->assertNull($fourth, 'At most one notice per hour per chat.');
    }

    public function test_a_refused_run_consumes_no_unit(): void
    {
        $this->monthly(1);
        $this->turn('one');
        foreach (['a', 'b', 'c'] as $text) {
            $this->turn($text);
        }

        $this->assertSame(1, $this->counter());
        $this->assertSame(1, AiRun::count());
        $this->assertSame(0, app(AiDailyRunQuota::class)->snapshot($this->fixture->business->fresh())['remaining']);
    }

    /** @dataProvider midnightZones */
    public function test_the_counter_resets_at_business_local_midnight(string $zone, bool $resetsAfterOneHour): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:30:00', 'UTC'));
        $this->fixture->business->update(['timezone' => $zone]);
        $this->monthly(1);

        $this->assertSame('Bot answer.', $this->turn('one')[0]->content);
        $this->assertSame('daily_budget_reached', $this->turn('two')[0]->metadata['error_type']);

        // 11:30 UTC: past local midnight in Auckland (UTC+13), still the same local day in Los Angeles (UTC-8).
        Carbon::setTestNow(Carbon::parse('2026-12-10 11:30:00', 'UTC'));
        [$reply, $llm] = $this->turn('three');
        if ($resetsAfterOneHour) {
            $this->assertSame('Bot answer.', $reply->content);
            $this->assertCount(1, $llm->requests);
            $this->assertSame(2, DB::table('ai_daily_usage_counters')->count(), 'A new local date is a new counter row.');
        } else {
            $this->assertSame([], $llm->requests);
            $this->assertSame(1, DB::table('ai_daily_usage_counters')->count());
        }
    }

    public static function midnightZones(): array
    {
        return ['Auckland already past midnight' => ['Pacific/Auckland', true], 'Los Angeles still the same day' => ['America/Los_Angeles', false]];
    }

    public function test_the_snapshot_reports_usage_limit_and_the_local_reset_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:30:00', 'UTC'));
        $this->fixture->business->update(['timezone' => 'Asia/Karachi']);
        $this->monthly(5);
        $this->turn('one');

        $snapshot = app(AiBillingApiService::class)->ownerOverview($this->fixture->business->fresh())['ai_daily_limit'];

        $this->assertSame(['applies' => true, 'limit' => 5, 'used_today' => 1, 'remaining' => 4, 'timezone' => 'Asia/Karachi'], collect($snapshot)->except('resets_at')->all());
        $this->assertTrue(Carbon::parse($snapshot['resets_at'])->equalTo(Carbon::parse('2026-12-10 19:00:00', 'UTC')), 'Midnight Asia/Karachi is 19:00 UTC.');
    }

    public function test_the_effective_limit_is_the_lower_of_platform_and_plan(): void
    {
        $this->monthly(5);
        $quota = app(AiDailyRunQuota::class);
        $business = $this->fixture->business->fresh();

        Config::set('agent.limits.business_daily_turns', 2);
        $this->assertSame(2, $quota->effectiveLimit($business));
        $this->turn('one');
        $this->turn('two');
        [$blocked, $llm] = $this->turn('three');
        $this->assertSame('daily_budget_reached', $blocked->metadata['error_type']);
        $this->assertSame([], $llm->requests);
        $this->assertSame(2, $this->counter(), 'A platform refusal consumes no plan unit.');

        Config::set('agent.limits.business_daily_turns', 100);
        $this->assertSame(5, $quota->effectiveLimit($business));
        $this->assertSame(100, $quota->platformLimit());
    }

    public function test_a_lower_plan_limit_wins_over_a_higher_platform_limit(): void
    {
        Config::set('agent.limits.business_daily_turns', 100);
        $this->monthly(1);
        $this->turn('one');
        [$blocked] = $this->turn('two');
        $this->assertSame('daily_budget_reached', $blocked->metadata['error_type']);
    }

    public function test_payg_is_unaffected_even_if_a_plan_source_reports_a_limit(): void
    {
        BusinessBillingMode::query()->create([
            'business_id' => $this->fixture->business->id, 'mode' => BusinessBillingMode::MODE_PREPAID, 'source' => BusinessBillingMode::SOURCE_SWITCHED,
            'effective_from' => now()->subDays(30), 'reason' => 'test',
        ]);
        FakePlanEntitlementSource::bind(['ai_bot'], ['ai_daily_runs' => 1]);

        foreach (['one', 'two', 'three'] as $text) {
            $this->assertSame('Bot answer.', $this->turn($text)[0]->content);
        }
        $this->assertSame(0, DB::table('ai_daily_usage_counters')->count());
        $this->assertFalse(app(AiBillingApiService::class)->ownerOverview($this->fixture->business->fresh())['ai_daily_limit']['applies']);
    }

    public function test_legacy_restaurants_are_unaffected(): void
    {
        FakePlanEntitlementSource::bind(['ai_bot'], ['ai_daily_runs' => 1]);
        foreach (['one', 'two', 'three'] as $text) {
            $this->assertSame('Bot answer.', $this->turn($text)[0]->content);
        }
        $this->assertSame(0, DB::table('ai_daily_usage_counters')->count());
    }

    public function test_a_monthly_restaurant_without_a_plan_limit_keeps_only_the_platform_limit(): void
    {
        $this->monthly(null);
        foreach (['one', 'two', 'three', 'four'] as $text) {
            $this->assertSame('Bot answer.', $this->turn($text)[0]->content);
        }
        $this->assertSame(0, DB::table('ai_daily_usage_counters')->count());
        $this->assertNull(app(AiDailyRunQuota::class)->snapshot($this->fixture->business->fresh())['limit']);

        Config::set('agent.limits.business_daily_turns', 4);
        $this->assertSame('daily_budget_reached', $this->turn('five')[0]->metadata['error_type']);
    }

    public function test_the_production_binding_changes_nothing(): void
    {
        $this->assertSame([], app(\App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource::class)->limitsFor($this->fixture->business));
        foreach (['one', 'two'] as $text) {
            $this->assertSame('Bot answer.', $this->turn($text)[0]->content);
        }
        $this->assertSame(0, DB::table('ai_daily_usage_counters')->count());
    }

    public function test_failed_runs_and_retries_each_count_one_unit(): void
    {
        $this->monthly(3);

        // A turn whose provider call fails still ends as a (failed) run and used its unit.
        $this->turn('one', new ScriptedLlm([new \RuntimeException('provider down')]));
        $this->assertSame(1, $this->counter());

        // A worker that died mid-turn leaves a 'running' run; the retry starts a new run and takes a new unit.
        $inbound = app(ConversationService::class)->simulateCustomerMessage($this->conversation(), 'two');
        AiRun::create(['business_id' => $this->fixture->business->id, 'conversation_id' => $inbound->conversation_id, 'message_id' => $inbound->id, 'request_id' => 'dead-worker', 'status' => 'running', 'latency_ms' => 0]);
        DB::table('ai_daily_usage_counters')->where('business_id', $this->fixture->business->id)->increment('runs');   // the dead attempt's unit
        $this->assertSame(2, $this->counter());
        $this->runJob($inbound, new ScriptedLlm([ScriptedLlm::text('Bot answer.')]));
        $this->assertSame(3, $this->counter());

        [$blocked, $llm] = $this->turn('three');
        $this->assertSame('daily_budget_reached', $blocked->metadata['error_type']);
        $this->assertSame([], $llm->requests);
    }

    public function test_a_queued_job_is_rechecked_when_it_runs_not_when_it_was_queued(): void
    {
        $this->monthly(2);
        $queuedA = app(ConversationService::class)->simulateCustomerMessage($this->conversation(), 'queued-a');
        $queuedB = app(ConversationService::class)->simulateCustomerMessage($this->conversation(), 'queued-b');
        $queuedC = app(ConversationService::class)->simulateCustomerMessage($this->conversation(), 'queued-c');

        // All three were enqueued while capacity existed; they run one after another and the third meets the limit.
        $this->assertSame('Bot answer.', $this->runJob($queuedA, new ScriptedLlm([ScriptedLlm::text('Bot answer.')]))[0]->content);
        $this->assertSame('Bot answer.', $this->runJob($queuedB, new ScriptedLlm([ScriptedLlm::text('Bot answer.')]))[0]->content);
        [$refused, $llm] = $this->runJob($queuedC, new ScriptedLlm([ScriptedLlm::text('Bot answer.')]));

        $this->assertSame('daily_budget_reached', $refused->metadata['error_type']);
        $this->assertSame([], $llm->requests);
        $this->assertSame(2, $this->counter());
    }

    public function test_the_reservation_is_conditional_so_it_never_passes_the_limit(): void
    {
        $this->monthly(3);
        $quota = app(AiDailyRunQuota::class);
        $business = $this->fixture->business->fresh();

        $taken = array_map(fn () => $quota->reserve($business), range(1, 10));

        $this->assertSame([true, true, true], array_slice($taken, 0, 3));
        $this->assertSame(array_fill(0, 7, false), array_slice($taken, 3));
        $this->assertSame(3, $this->counter());
        $this->assertSame(1, DB::table('ai_daily_usage_counters')->count());
    }

    public function test_lowering_a_plan_limit_below_todays_usage_refuses_without_going_negative(): void
    {
        $this->monthly(5);
        $this->turn('one');
        $this->turn('two');
        FakePlanEntitlementSource::bind(['ai_bot'], ['ai_daily_runs' => 1]);

        $this->assertSame('daily_budget_reached', $this->turn('three')[0]->metadata['error_type']);
        $this->assertSame(2, $this->counter());
        $this->assertSame(0, app(AiDailyRunQuota::class)->snapshot($this->fixture->business->fresh())['remaining']);
    }

    public function test_an_out_of_range_stored_limit_is_ignored_and_the_catalog_entry_is_selectable(): void
    {
        $this->monthly(0);
        $this->assertNull(app(AiDailyRunQuota::class)->planLimit($this->fixture->business->fresh()));
        $this->assertTrue(LimitCatalog::isSelectable('ai_daily_runs'));
    }
}
