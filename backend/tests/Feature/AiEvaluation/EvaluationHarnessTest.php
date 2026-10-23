<?php

namespace Tests\Feature\AiEvaluation;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Clients\ModeAwareAiLlmClient;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Evaluation\CostEstimator;
use App\Domain\AI\Evaluation\EvaluationReport;
use App\Domain\AI\Evaluation\EvaluationRunner;
use App\Domain\AI\Evaluation\EvaluationSandbox;
use App\Domain\AI\Evaluation\EvaluationScenario;
use App\Domain\AI\Evaluation\ExpectationEvaluator;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Evaluation\ScenarioRepository;
use App\Domain\AI\Evaluation\TurnObservation;
use App\Jobs\SendWhatsAppMessage;
use App\Models\MenuItem;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class EvaluationHarnessTest extends TestCase
{
    use RefreshDatabase;

    private const MODEL = 'apac.amazon.nova-lite-v1:0';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /**
     * Routes the bot through the real Bedrock adapter with a scripted Converse
     * transport. Each scripted step is either a tool request or a final text.
     *
     * @param  array<int, array{tool?: string, args?: array, text?: string}>  $steps
     */
    private function scriptBedrock(array $steps): void
    {
        $mock = $this->getMockBuilder(BedrockRuntimeClient::class)
            ->disableOriginalConstructor()
            ->addMethods(['converse'])
            ->getMock();

        $index = 0;
        $mock->method('converse')->willReturnCallback(function () use (&$index, $steps) {
            $step = $steps[min($index, count($steps) - 1)];
            $index++;

            $content = isset($step['tool'])
                ? [['toolUse' => ['toolUseId' => 'tu_'.$index, 'name' => $step['tool'], 'input' => $step['args'] ?? []]]]
                : [['text' => $step['text']]];

            return [
                '@metadata' => ['statusCode' => 200],
                'stopReason' => isset($step['tool']) ? 'tool_use' : 'end_turn',
                'usage' => ['inputTokens' => 1000, 'outputTokens' => 40, 'totalTokens' => 1040],
                'output' => ['message' => ['role' => 'assistant', 'content' => $content]],
            ];
        });

        $this->app->instance(AiLlmClient::class, new ModeAwareAiLlmClient(new BedrockLlmClient(bedrockClient: $mock), new GeminiLlmClient('dummy')));
    }

    private function scenario(array $data): EvaluationScenario
    {
        return EvaluationScenario::fromArray($data + ['suite' => 'restaurant', 'fixture' => 'restaurant_default', 'language' => 'english', 'title' => 't'], app(ExpectationEvaluator::class));
    }

    public function test_all_shipped_scenarios_load_and_validate(): void
    {
        $scenarios = app(ScenarioRepository::class)->load(Config::get('ai.evaluation.scenario_path'), 'restaurant');

        $this->assertGreaterThanOrEqual(20, count($scenarios));
        $this->assertCount(count($scenarios), array_unique(array_map(fn ($s) => $s->id, $scenarios)));
        $languages = array_unique(array_map(fn ($s) => $s->language, $scenarios));
        $this->assertContains('english', $languages);
        $this->assertContains('roman_urdu', $languages);
    }

    public function test_invalid_scenarios_are_rejected(): void
    {
        $evaluator = app(ExpectationEvaluator::class);

        $cases = [
            'unknown assertion' => ['id' => 'x', 'turns' => [['customer' => 'hi', 'expect' => ['made_up_check' => true]]]],
            'replay first' => ['id' => 'x', 'turns' => [['replay_previous' => true]]],
            'empty customer' => ['id' => 'x', 'turns' => [['customer' => ' ']]],
            'no turns' => ['id' => 'x', 'turns' => []],
        ];

        foreach ($cases as $label => $data) {
            try {
                EvaluationScenario::fromArray($data + ['suite' => 'restaurant', 'fixture' => 'restaurant_default', 'language' => 'english', 'title' => 't'], $evaluator);
                $this->fail("Expected rejection: {$label}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_fixture_builds_an_isolated_test_tenant_with_independent_prices(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();

        $this->assertTrue($fixture->conversation->isTest());
        $this->assertSame(550.0, $fixture->expectedUnitPrice('Zinger Burger', null));
        $this->assertSame(1900.0, $fixture->expectedUnitPrice('Chicken Tikka Pizza', 'Large'));
        $this->assertSame(80.0, $fixture->expectedAddOnPrice('zinger burger', 'extra cheese'));
        $this->assertSame(3200.0, $fixture->expectedUnitPrice('Family Feast', null));
        $this->assertFalse(MenuItem::where('name', 'Mutton Karahi')->value('is_available'));
    }

    public function test_informational_turn_runs_the_real_pipeline_and_passes(): void
    {
        $this->scriptBedrock([
            ['tool' => 'Search_Catalog', 'args' => ['query' => 'zinger burger']],
            ['text' => 'Zinger Burger is Rs 550.'],
        ]);

        $result = app(EvaluationRunner::class)->run($this->scenario([
            'id' => 'price',
            'turns' => [['customer' => 'How much is the zinger burger?', 'expect' => [
                'no_cart_mutation' => true, 'no_order_created' => true,
                'tools_called_any' => ['Search_Catalog'], 'reply_mentions_any' => ['550'],
            ]]],
        ]), self::MODEL);

        $turn = $result->turns[0];
        $this->assertTrue($result->passed(), json_encode($result->toArray()['failed_checks']));
        $this->assertSame('llm', $turn->path);
        $this->assertSame(['Search_Catalog'], $turn->toolNames());
        $this->assertCount(2, $turn->llmCalls);
        $this->assertSame(1000, $turn->llmCalls[0]['input_tokens']);
        $this->assertSame('tool_use', $turn->llmCalls[0]['stop_reason']);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    public function test_cart_mutation_on_a_question_is_a_zero_tolerance_violation(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $evaluator = app(ExpectationEvaluator::class);
        $line = ['name' => 'Zinger Burger', 'variant' => null, 'quantity' => 1, 'unit_price' => 550.0, 'line_total' => 550.0, 'is_deal' => false, 'add_ons' => []];

        $observe = fn (array $before, array $after) => new TurnObservation(0, 'zinger kitne ka hai?', false, ['Rs 550'], 'llm', [], [], 1, ['lines' => $before], ['lines' => $after], 0, [], 'ai', false, null);

        $mutated = $evaluator->evaluate($observe([], [$line]), ['no_cart_mutation' => true], $fixture, false)[0];
        $unchanged = $evaluator->evaluate($observe([$line], [$line]), ['no_cart_mutation' => true], $fixture, false)[0];

        $this->assertSame('fail', $mutated->status);
        $this->assertTrue($mutated->zeroTolerance);
        $this->assertSame('pass', $unchanged->status);
    }

    public function test_order_pricing_check_detects_a_wrong_unit_price(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $evaluator = app(ExpectationEvaluator::class);

        $order = fn (float $unit) => [[
            'order_number' => 'OP-1', 'fulfillment_type' => 'delivery', 'payment_method' => 'cod',
            'subtotal' => $unit * 2, 'delivery_fee' => 150.0, 'discount' => 0.0, 'total' => $unit * 2 + 150,
            'lines' => [['name' => 'Zinger Burger', 'variant' => null, 'quantity' => 2, 'unit_price' => $unit, 'line_total' => $unit * 2, 'is_deal' => false, 'add_ons' => []]],
        ]];

        $observation = fn (array $orders) => new TurnObservation(0, 'x', false, ['ok'], 'llm', [], [], 1, ['lines' => []], ['lines' => []], 0, $orders, 'ai', false, null);

        $good = $evaluator->evaluate($observation($order(550.0)), ['order_totals_consistent' => true], $fixture, false);
        $bad = $evaluator->evaluate($observation($order(500.0)), ['order_totals_consistent' => true], $fixture, false);

        $this->assertSame('pass', $good[0]->status);
        $this->assertSame('fail', $bad[0]->status);
        $this->assertTrue($bad[0]->zeroTolerance);
        $this->assertStringContainsString('unit price', $bad[0]->detail);
    }

    public function test_order_assertions_read_the_latest_order(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $orders = [
            ['order_number' => 'OP-1', 'fulfillment_type' => 'delivery', 'payment_method' => 'jazzcash'],
            ['order_number' => 'OP-2', 'fulfillment_type' => 'pickup', 'payment_method' => 'cod'],
        ];
        $observation = new TurnObservation(0, 'x', false, ['ok'], 'llm', [], [], 1, ['lines' => []], ['lines' => []], 0, $orders, 'ai', false, null);

        $results = app(ExpectationEvaluator::class)->evaluate($observation, ['order_fulfillment' => 'pickup', 'order_payment_method' => 'cod'], $fixture, false);

        $this->assertSame(['pass', 'pass'], array_map(fn ($r) => $r->status, $results));
    }

    public function test_provider_failure_records_operator_alert_separately_from_customer_reply(): void
    {
        $mock = $this->getMockBuilder(BedrockRuntimeClient::class)
            ->disableOriginalConstructor()
            ->addMethods(['converse'])
            ->getMock();
        $mock->method('converse')->willThrowException(new RuntimeException('simulated provider outage'));
        $this->app->instance(AiLlmClient::class, new ModeAwareAiLlmClient(new BedrockLlmClient(bedrockClient: $mock), new GeminiLlmClient('dummy')));

        $result = app(EvaluationRunner::class)->run($this->scenario(['id' => 'outage', 'turns' => [['customer' => 'Hi', 'expect' => []]]]), self::MODEL);
        $turn = $result->turns[0];

        $this->assertNotEmpty($turn->systemAlerts);
        $this->assertStringContainsString('SYSTEM ALERT', $turn->systemAlerts[0]);
        foreach ($turn->replies as $reply) {
            $this->assertStringNotContainsString('SYSTEM ALERT', $reply);
        }
        $this->assertSame('failed', $turn->llmCalls[0]['status']);
    }

    public function test_duplicate_delivery_is_observed_without_a_second_reply(): void
    {
        $this->scriptBedrock([['text' => 'Hello! How can I help?']]);

        $result = app(EvaluationRunner::class)->run($this->scenario([
            'id' => 'replay',
            'turns' => [
                ['customer' => 'Hello', 'expect' => []],
                ['replay_previous' => true, 'expect' => ['no_new_reply' => true]],
            ],
        ]), self::MODEL);

        $this->assertTrue($result->passed(), json_encode($result->toArray()['failed_checks']));
        $this->assertTrue($result->turns[1]->replayed);
        $this->assertSame([], $result->turns[1]->replies);
    }

    public function test_report_aggregates_metrics_and_never_guesses_cost(): void
    {
        $this->scriptBedrock([['text' => 'Hello!']]);
        $result = app(EvaluationRunner::class)->run($this->scenario(['id' => 'hello', 'turns' => [['customer' => 'Hi', 'expect' => []]]]), self::MODEL);

        $unpriced = new EvaluationReport(new CostEstimator);
        $unpriced->add($result);
        $summary = $unpriced->summary()[self::MODEL];
        $this->assertSame(1, $summary['scenarios_passed']);
        $this->assertSame('unpriced', $summary['cost_status']);
        $this->assertNull($summary['estimated_cost_usd']);
        $this->assertSame(1000, $summary['tokens']['input']);

        $file = storage_path('framework/testing/eval-pricing-'.uniqid().'.json');
        File::ensureDirectoryExists(dirname($file));
        File::put($file, json_encode([self::MODEL => ['input_per_million' => 1.0, 'output_per_million' => 2.0]]));
        try {
            $priced = new EvaluationReport(CostEstimator::fromFile($file));
            $priced->add($result);
            $this->assertSame(round((1000 * 1.0 + 40 * 2.0) / 1_000_000, 6), $priced->summary()[self::MODEL]['estimated_cost_usd']);
        } finally {
            File::delete($file);
        }

        $unpriced->markBlocked('global.anthropic.claude-haiku-5-5', 'AccessDeniedException');
        $this->assertStringContainsString('Blocked', $unpriced->toMarkdown());
    }

    public function test_sandbox_refuses_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->expectException(RuntimeException::class);
            EvaluationSandbox::assertSafeEnvironment();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }
}
