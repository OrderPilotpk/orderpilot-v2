<?php

namespace Tests\Feature;

use App\Domain\Agent\BotHealthReport;
use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Is the bot healthy?" from data already recorded: failures, stuck turns, Bedrock throttling and chats
 * waiting for staff.
 */
class BotHealthTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Conversation $conversation;

    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $this->business = $fixture->business;
        $this->conversation = $fixture->conversation;
        $this->message = app(ConversationService::class)->simulateCustomerMessage($fixture->conversation, 'hello');
    }

    private function makeRun(string $status, int $latency = 3000, ?\DateTimeInterface $at = null): AiRun
    {
        $run = AiRun::create([
            'business_id' => $this->business->id, 'conversation_id' => $this->conversation->id, 'message_id' => $this->message->id,
            'request_id' => (string) Str::uuid(), 'status' => $status, 'latency_ms' => $latency,
        ]);
        if ($at) {
            $run->forceFill(['created_at' => $at])->save();
        }

        return $run;
    }

    private function providerCall(string $status, ?string $code = null, ?int $http = null): void
    {
        AiProviderCall::create([
            'business_id' => $this->business->id, 'provider' => 'bedrock', 'provider_mode' => 'managed', 'call_type' => 'converse',
            'requested_model' => 'global.anthropic.claude-haiku-5-5', 'status' => $status, 'provider_error_code' => $code, 'http_status' => $http, 'started_at' => now(),
        ]);
    }

    public function test_a_quiet_system_is_ok(): void
    {
        $report = app(BotHealthReport::class)->build();

        $this->assertSame('ok', $report['status']);
        $this->assertSame(0, $report['turns']['total']);
        $this->assertNull($report['turns']['latency_ms']['avg']);
    }

    public function test_counts_failures_latency_and_the_alert_threshold(): void
    {
        foreach (range(1, 18) as $i) {
            $this->makeRun('completed', 1000 + $i * 100);
        }
        $this->makeRun('failed');
        $this->makeRun('failed');

        $report = app(BotHealthReport::class)->build();

        $this->assertSame(20, $report['turns']['total']);
        $this->assertSame(2, $report['turns']['failed']);
        $this->assertSame(0.1, $report['turns']['failure_rate']);
        $this->assertSame('alert', $report['status'], '10% of 20 turns failed.');
        $this->assertSame(1950, $report['turns']['latency_ms']['avg']);
        $this->assertSame(2700, $report['turns']['latency_ms']['p95']);
    }

    public function test_a_few_failures_in_a_small_sample_are_not_an_alert(): void
    {
        $this->makeRun('completed');
        $this->makeRun('failed');

        $this->assertNotSame('alert', app(BotHealthReport::class)->build()['status']);
    }

    public function test_throttling_and_stuck_runs_raise_a_warning(): void
    {
        $this->providerCall('failed', 'ThrottlingException', 429);
        $this->providerCall('success');

        $report = app(BotHealthReport::class)->build();
        $this->assertSame('warn', $report['status']);
        $this->assertSame(1, $report['provider']['throttled']);
        $this->assertSame(['ThrottlingException' => 1], $report['provider']['failures_by_error_code']);

        AiProviderCall::query()->delete();
        $this->makeRun('running', 0, now()->subMinutes(30));
        $this->assertSame(1, app(BotHealthReport::class)->build()['turns']['stuck_running']);
        $this->assertSame('warn', app(BotHealthReport::class)->build()['status']);
    }

    public function test_the_command_and_the_superadmin_endpoint_report_the_same_data(): void
    {
        $this->makeRun('completed');

        $this->artisan('bot:health', ['--json' => true])->expectsOutputToContain('"status": "ok"')->assertSuccessful();

        $admin = User::factory()->create(['is_superadmin' => true]);
        $token = $admin->createToken('t')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/v1/superadmin/bot-health?hours=6')
            ->assertOk()->assertJsonPath('data.status', 'ok')->assertJsonPath('data.turns.total', 1)->assertJsonPath('data.window_hours', 6);

        $this->app['auth']->forgetGuards(); // the guard keeps the previous request's user within one test
        $owner = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer '.$owner->createToken('t')->plainTextToken)->getJson('/api/v1/superadmin/bot-health')->assertStatus(403);
    }

    public function test_fail_on_alert_makes_the_command_exit_with_an_error(): void
    {
        foreach (range(1, 20) as $i) {
            $this->makeRun('failed');
        }

        $this->artisan('bot:health', ['--fail-on-alert' => true])->assertFailed();
    }
}
