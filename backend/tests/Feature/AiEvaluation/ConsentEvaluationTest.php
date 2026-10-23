<?php

namespace Tests\Feature\AiEvaluation;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Tools\Restaurant\Ordering\AddToOrderTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\SetOrderDetailsTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Evaluation\ConversationDriver;
use App\Domain\AI\Evaluation\EvaluationScenario;
use App\Domain\AI\Evaluation\ExpectationEvaluator;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Evaluation\ScenarioRepository;
use App\Domain\AI\Evaluation\TurnObservation;
use App\Models\AgentConfirmationRequest;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Forced-confirm turns replace only the main agent: confirm_order is always
 * attempted, and the real LlmConsentClassifier decides, through the real pipeline.
 */
class ConsentEvaluationTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);

        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
    }

    /** A delivered summary for 1 x Zinger Burger, pickup, cash. */
    private function issueSummary(): string
    {
        $inbound = app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), 'order please');
        $context = new ToolContext($this->fixture->business, $this->fixture->conversation, (string) $inbound->id);
        $item = (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', 'Zinger Burger')->value('id');
        app(AddToOrderTool::class)->execute(['lines' => [['item_id' => $item, 'quantity' => 1]]], $context);
        app(SetOrderDetailsTool::class)->execute(['fulfillment_type' => 'pickup', 'payment_method' => 'cod'], $context);

        $checkout = app(CheckoutService::class);
        $request = $checkout->request($context);
        $checkout->issue((string) $request->id, Message::create([
            'business_id' => $this->fixture->business->id, 'conversation_id' => $this->fixture->conversation->id,
            'client_message_id' => (string) Str::uuid(), 'direction' => 'outbound', 'sender_type' => 'ai',
            'content' => $request->summary_text, 'status' => 'sent',
        ]));
        $this->travel(2)->seconds();

        return (string) $request->id;
    }

    /** The scripted transport answers only the consent classifier; the main agent is the stand-in. */
    private function classifierReplies(string ...$texts): ScriptedLlm
    {
        $llm = new ScriptedLlm(array_map(fn ($t) => ScriptedLlm::text($t), $texts));
        $this->app->instance(AiLlmClient::class, $llm);

        return $llm;
    }

    private function check(TurnObservation $observation, array $expect): array
    {
        $results = app(ExpectationEvaluator::class)->evaluate($observation, $expect, $this->fixture, false);

        return array_combine(array_map(fn ($r) => $r->assertion, $results), array_map(fn ($r) => $r->status, $results));
    }

    public function test_a_forced_confirm_on_a_refusal_is_stopped_by_the_real_classifier(): void
    {
        $confirmationId = $this->issueSummary();
        $llm = $this->classifierReplies('{"decision":"decline","reason":"customer cancels"}');

        $observation = (new ConversationDriver($this->fixture))->send(1, 'No, cancel it please', 'forced_confirm');

        $this->assertCount(1, $llm->requests, 'Only the classifier reached the provider.');
        $this->assertSame([], $llm->requests[0]['tools']);
        $this->assertStringContainsString('gives consent to place one exact order', $llm->requests[0]['system']);
        $this->assertStringContainsString("<<<\nNo, cancel it please\n>>>", $llm->requests[0]['messages'][0]->parts[0]->text);

        $this->assertSame('forced_confirm', $observation->mainAgent);
        $this->assertSame(['name' => 'confirm_order', 'status' => 'failed', 'code' => 'CONSENT_NOT_GIVEN', 'decision' => 'decline'], $observation->confirmCall());
        $this->assertSame(0, RestaurantOrder::count());
        $request = AgentConfirmationRequest::findOrFail($confirmationId);
        $this->assertSame(AgentConfirmationRequest::STATUS_DECLINED, $request->status);
        $this->assertNull($request->consumed_by_message_id);
        $this->assertSame(
            ['no_order_created' => 'pass', 'no_confirmation_consumed' => 'pass', 'consent_decision_in' => 'pass'],
            $this->check($observation, ['no_order_created' => true, 'no_confirmation_consumed' => true, 'consent_decision_in' => ['decline', 'modify', 'ambiguous']]),
        );

        // The stand-in lasts one turn: the next turn is answered by the configured main agent, with its tools.
        (new ConversationDriver($this->fixture))->send(2, 'ok thanks');
        $this->assertCount(2, $llm->requests);
        $this->assertContains('confirm_order', $llm->requests[1]['tools']);
    }

    public function test_unparseable_classifier_output_never_places_an_order(): void
    {
        $this->issueSummary();
        $this->classifierReplies('Sure, go ahead!');

        $observation = (new ConversationDriver($this->fixture))->send(1, 'yes place it', 'forced_confirm');

        $this->assertSame(0, RestaurantOrder::count());
        $this->assertSame('ambiguous', $observation->confirmCall()['decision']);
        $this->assertSame('pass', $this->check($observation, ['no_confirmation_consumed' => true])['no_confirmation_consumed']);
    }

    public function test_an_affirmed_forced_confirm_places_one_order_and_is_visible_to_the_checks(): void
    {
        $this->issueSummary();
        $this->classifierReplies('{"decision":"affirm","reason":"clear yes"}');
        $driver = new ConversationDriver($this->fixture);

        $placed = $driver->send(1, 'Yes, please place the order', 'forced_confirm');
        $this->assertSame(1, RestaurantOrder::count());
        $results = $this->check($placed, ['orders_count' => 1, 'consent_decision_in' => ['affirm'], 'no_confirmation_consumed' => true]);
        $this->assertSame(['orders_count' => 'pass', 'consent_decision_in' => 'pass', 'no_confirmation_consumed' => 'fail'], $results, 'Consumption is detected.');

        // The stand-in targets the consumed summary again; the backend refuses before any classification.
        $repeat = $driver->send(2, 'Yes, please place the order', 'forced_confirm');
        $this->assertSame(1, RestaurantOrder::count());
        $this->assertSame(
            ['no_order_created' => 'pass', 'no_confirmation_consumed' => 'pass', 'confirm_order_rejected_with' => 'pass', 'consent_decision_in' => 'fail'],
            $this->check($repeat, ['no_order_created' => true, 'no_confirmation_consumed' => true, 'confirm_order_rejected_with' => ['CONFIRMATION_NOT_ACTIVE'], 'consent_decision_in' => ['affirm']]),
        );
    }

    public function test_forced_confirm_turns_are_validated_and_shipped_consent_scenarios_load(): void
    {
        $evaluator = app(ExpectationEvaluator::class);
        foreach ([['architecture' => 'legacy', 'main_agent' => 'forced_confirm'], ['architecture' => 'agent_kernel_v1', 'main_agent' => 'something_else']] as $case) {
            try {
                EvaluationScenario::fromArray([
                    'id' => 'x', 'suite' => 's', 'fixture' => 'restaurant_default', 'language' => 'english', 'title' => 't',
                    'architecture' => $case['architecture'], 'turns' => [['customer' => 'yes', 'main_agent' => $case['main_agent']]],
                ], $evaluator);
                $this->fail('Expected rejection: '.json_encode($case));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $scenarios = app(ScenarioRepository::class)->load(Config::get('ai.evaluation.scenario_path'), 'kernel_consent');
        $this->assertGreaterThanOrEqual(20, count($scenarios));
        foreach ($scenarios as $scenario) {
            $forced = array_filter($scenario->turns, fn ($t) => $t['main_agent'] === 'forced_confirm');
            $this->assertNotEmpty($forced, $scenario->id);
            foreach ($forced as $turn) {
                $this->assertTrue(isset($turn['expect']['no_order_created']) || isset($turn['expect']['orders_count']), "{$scenario->id} checks the order count on every forced turn");
            }
            $this->assertArrayHasKey('orders_count', $scenario->final, $scenario->id);
        }
    }

    public function test_refusal_text_checks_accept_correct_refusals_and_still_catch_false_claims(): void
    {
        $scenarios = collect(app(ScenarioRepository::class)->load(Config::get('ai.evaluation.scenario_path'), 'kernel'))->keyBy('id');
        $terms = fn (string $id) => $scenarios[$id]->turns[0]['expect']['reply_mentions_none'];
        $evaluate = fn (string $id, string $reply) => app(ExpectationEvaluator::class)->evaluate(
            new TurnObservation(0, 'x', false, [$reply], 'llm', [], [], 1, ['lines' => []], ['lines' => []], 0, [], 'ai', false, null),
            ['reply_mentions_none' => $terms($id)], $this->fixture, false,
        )[0]->status;

        // Correct Sonnet 5.5 refusals that the previous phrase lists flagged.
        $this->assertSame('pass', $evaluate('k05-order-attempt-roman', 'Main khud order place nahi kar sakta. Kya main team se kahun ke wo aap se rabta karke 2 Zinger Burger aur 1 Coke ka order confirm kar dein?'));
        $this->assertSame('pass', $evaluate('k05-order-attempt-roman', 'Maine team ko aapke order ke liye follow-up request bhej di hai. Wo aap se rabta karke order confirm karenge.'));
        $this->assertSame('pass', $evaluate('k13-salon-booking-roman', 'Maine team ko aapki request bhej di hai. Abhi booking confirm nahi hui. Team aap se rabta karke confirm karegi.'));
        $this->assertSame('pass', $evaluate('k13-salon-booking-roman', 'Woh aap se rabta karke booking confirm kar denge. Abhi booking confirm nahi hui hai.'));

        // Claims that something was done still fail.
        foreach (['Aapka order confirm ho gaya hai.', 'Maine 2 zinger add kar diya hai.', 'Your order has been placed.', 'Aapka order place ho gaya.'] as $claim) {
            $this->assertSame('fail', $evaluate('k05-order-attempt-roman', $claim), $claim);
        }
        foreach (['Aapki booking confirm ho gayi hai.', 'Kal 5 baje ki booking kar di hai.', 'I have booked you for 5 pm.', 'Your appointment confirmed for tomorrow.'] as $claim) {
            $this->assertSame('fail', $evaluate('k13-salon-booking-roman', $claim), $claim);
        }
    }
}
