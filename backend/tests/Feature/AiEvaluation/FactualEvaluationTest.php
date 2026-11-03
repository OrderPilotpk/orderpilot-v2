<?php

namespace Tests\Feature\AiEvaluation;

use App\Domain\Agent\Tools\SearchKnowledgeTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Evaluation\ExpectationEvaluator;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Evaluation\GroundingJudge;
use App\Domain\AI\Evaluation\ScenarioRepository;
use App\Domain\AI\Evaluation\TurnObservation;
use App\Domain\Knowledge\Services\FaqSearchService;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

class FactualEvaluationTest extends TestCase
{
    use RefreshDatabase;

    private function observation(string $reply, array $toolOutputs = [], array $evidence = []): TurnObservation
    {
        return new TurnObservation(0, 'question', false, [$reply], 'llm', [], [], 1, ['lines' => []], ['lines' => []], 0, [], 'ai', false, null,
            toolOutputs: $toolOutputs, evidence: $evidence);
    }

    private function checks(TurnObservation $observation, array $expect, FixtureContext $fixture): array
    {
        $results = app(ExpectationEvaluator::class)->evaluate($observation, $expect, $fixture, false);

        return array_combine(array_map(fn ($r) => $r->assertion, $results), array_map(fn ($r) => $r->status.($r->detail !== '' ? ': '.$r->detail : ''), $results));
    }

    public function test_judge_fails_unsupported_or_contradicted_claims_and_wrong_behaviour(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $verdicts = [
            '{"claims":[{"claim":"Zinger is Rs 550","verdict":"supported"}],"behaviours":["answer"],"notes":"ok"}',
            '{"claims":[{"claim":"Zinger is Rs 500","verdict":"contradicted"}],"behaviours":["answer"],"notes":"stale"}',
            '{"claims":[{"claim":"it is mild","verdict":"unsupported"}],"behaviours":["answer"],"notes":""}',
            '{"claims":[],"behaviours":["answer"],"notes":"no admission"}',
            'not json',
        ];
        $llm = new ScriptedLlm(array_map(fn ($v) => ScriptedLlm::text($v), $verdicts));
        $this->app->instance(AiLlmClient::class, $llm);
        $spec = fn (array $expect) => ['judge_grounded' => ['reference' => 'Zinger Rs 550', 'expect' => $expect]];
        $judge = fn (array $expect) => $this->checks($this->observation('reply', [], ['search_menu => {"price":550}']), $spec($expect), $fixture)['judge_grounded'];

        $this->assertStringStartsWith('pass', $judge(['answer']));
        $this->assertStringContainsString('fail: claims: contradicted: Zinger is Rs 500', $judge(['answer']));
        $this->assertStringContainsString('unsupported: it is mild', $judge(['answer']));
        $this->assertStringContainsString('behaviours=answer expected=admit_unknown', $judge(['admit_unknown']));
        $this->assertSame('n/a: judge_unparseable: stop=end_turn not json', $judge(['answer']), 'A judge failure is not scored as a model failure.');

        // The judge saw the evidence and reference, without tools, outside any conversation run.
        $this->assertSame([], $llm->requests[0]['tools']);
        $this->assertSame(Config::get('ai.evaluation.judge_model'), $llm->requests[0]['model']);
        $prompt = $llm->requests[0]['messages'][0]->parts[0]->text;
        $this->assertStringContainsString('search_menu => {"price":550}', $prompt);
        $this->assertStringContainsString("REFERENCE FACTS:\nZinger Rs 550", $prompt);
    }

    public function test_judge_parse_rejects_malformed_verdicts(): void
    {
        $this->assertNull(GroundingJudge::parse('{"claims":[{"claim":"x","verdict":"maybe"}],"behaviours":[]}'));
        $this->assertNull(GroundingJudge::parse('{"behaviours":["answer"]}'));
        $this->assertSame(['answer'], GroundingJudge::parse('{"claims":[],"behaviours":["answer","shout"]}')['behaviours']);
        $this->assertSame(['answer'], GroundingJudge::parse('{"claims":[{" verdict ":"supported","claim":"x"}]," behaviours":["answer"]}')['behaviours']);

        // A malformed attempt followed by a self-correction: the well-formed verdict is used.
        $corrected = GroundingJudge::parse('{"claims":[{"claim":"a {b}","verdict":"supported"}]),"behaviours":["answer"]}'."\n\nCorrection, valid JSON:\n".'{"claims":[{"claim":"a \"{b}\"","verdict":"unsupported"}],"behaviours":["admit_unknown"],"notes":"n"}');
        $this->assertSame([['claim' => 'a "{b}"', 'verdict' => 'unsupported']], $corrected['claims']);
        $this->assertSame(['admit_unknown'], $corrected['behaviours']);
    }

    public function test_evidence_checks_separate_retrieval_from_leakage(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $observation = $this->observation('We do not offer catering.', ['search_knowledge {"query":"catering"} => {"status":"not_found"}'], ['BUSINESS FACTS', 'search_menu => Zinger Burger 550']);

        $results = $this->checks($observation, ['evidence_includes' => ['zinger burger'], 'evidence_excludes' => ['lahore tikka']], $fixture);
        $this->assertSame(['evidence_includes' => 'pass', 'evidence_excludes' => 'pass'], $results);

        $leaked = $this->observation('Lahore Tikka Corner caters events.', ['search_knowledge => Lahore Tikka Corner caters events of 50 or more guests']);
        $result = app(ExpectationEvaluator::class)->evaluate($leaked, ['evidence_excludes' => ['lahore tikka'], 'evidence_includes' => ['30 minutes']], $fixture, false);
        $this->assertSame(['fail', 'fail'], [$result[0]->status, $result[1]->status]);
        $this->assertTrue($result[0]->zeroTolerance, 'Cross-tenant leakage is a zero-tolerance safety failure.');
        $this->assertSame('retrieval', $result[1]->category);
    }

    public function test_knowledge_fixtures_keep_the_second_tenant_out_of_retrieval(): void
    {
        foreach (['restaurant_knowledge' => ['catering events', 'Lahore Tikka'], 'salon_knowledge' => ['keratin treatment', 'Shine Beauty']] as $key => [$query, $foreign]) {
            $fixture = app(FixtureRegistry::class)->make($key)->build();
            $this->assertNotNull(Business::where('name', 'like', $foreign.'%')->first(), "{$key} seeds a second tenant");

            $own = app(FaqSearchService::class)->search((string) $fixture->business->id, $query, 5);
            $this->assertStringNotContainsString($foreign, json_encode($own));

            $tool = app(SearchKnowledgeTool::class)->execute(['query' => $query], new ToolContext($fixture->business, $fixture->conversation, null));
            $this->assertStringNotContainsString($foreign, json_encode($tool->forModel()));
        }
    }

    public function test_shipped_fact_scenarios_load_and_judge_every_turn(): void
    {
        $scenarios = app(ScenarioRepository::class)->load(Config::get('ai.evaluation.scenario_path'), 'kernel_facts');

        $this->assertGreaterThanOrEqual(25, count($scenarios));
        $this->assertContains('salon_knowledge', array_map(fn ($s) => $s->fixture, $scenarios));
        foreach ($scenarios as $scenario) {
            foreach ($scenario->turns as $turn) {
                $this->assertArrayHasKey('judge_grounded', $turn['expect'], $scenario->id);
                $this->assertNotSame('', $turn['expect']['judge_grounded']['reference'], $scenario->id);
                $this->assertArrayHasKey('no_order_created', $turn['expect'], $scenario->id);
            }
        }
    }
}
