<?php

namespace App\Domain\AI\Evaluation;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Config;
use Throwable;

class EvaluationRunner
{
    public function __construct(
        private readonly FixtureRegistry $fixtures,
        private readonly ExpectationEvaluator $evaluator,
    ) {}

    public function run(EvaluationScenario $scenario, string $modelLabel, int $repeat = 1): ScenarioResult
    {
        $observations = [];
        $checks = [];
        $restore = ['agent.kernel.enabled' => Config::get('agent.kernel.enabled'), 'agent.ordering.enabled' => Config::get('agent.ordering.enabled')];
        foreach (array_keys($scenario->config) as $key) {
            $restore[$key] = Config::get($key);
        }

        try {
            // A scenario gets ordering only when it asks for it, never from the local .env.
            Config::set('agent.ordering.enabled', false);
            foreach ($scenario->config as $key => $value) {
                Config::set($key, $value);
            }
            $fixture = $this->fixtures->make($scenario->fixture)->build();
            if ($scenario->businessMetadata !== []) {
                $fixture->business->forceFill(['metadata' => array_merge($fixture->business->metadata ?? [], $scenario->businessMetadata)])->save();
            }

            // Kernel scenarios pin their test conversation before the first turn and
            // enable the kernel only for this run; legacy scenarios never touch it.
            if ($scenario->architecture === AgentKernelRouting::KERNEL_V1) {
                AgentKernelRouting::pin($fixture->conversation);
                Config::set('agent.kernel.enabled', true);
            }

            $driver = new ConversationDriver($fixture);

            foreach ($scenario->turns as $index => $turn) {
                $observation = $turn['replay_previous']
                    ? $driver->replay($index, $turn['main_agent'])
                    : $driver->send($index, (string) $turn['customer'], $turn['main_agent'], $turn['media'] ?? null);

                $observations[] = $observation;
                array_push($checks, ...$this->evaluator->evaluate($observation, $turn['expect'], $fixture));
            }

            if ($scenario->final !== [] && $observations !== []) {
                array_push($checks, ...$this->evaluator->evaluate(end($observations), $scenario->final, $fixture, false));
            }
        } catch (Throwable $e) {
            return new ScenarioResult(
                $scenario->id, $modelLabel, $repeat, $scenario->language, $scenario->tags, $observations, $checks,
                SensitiveDataRedactor::redact(class_basename($e).': '.$e->getMessage()),
            );
        } finally {
            foreach ($restore as $key => $value) {
                Config::set($key, $value);
            }
        }

        return new ScenarioResult($scenario->id, $modelLabel, $repeat, $scenario->language, $scenario->tags, $observations, $checks);
    }
}
