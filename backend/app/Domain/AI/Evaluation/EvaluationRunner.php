<?php

namespace App\Domain\AI\Evaluation;

use App\Services\SensitiveDataRedactor;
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

        try {
            $fixture = $this->fixtures->make($scenario->fixture)->build();
            $driver = new ConversationDriver($fixture);

            foreach ($scenario->turns as $index => $turn) {
                $observation = $turn['replay_previous']
                    ? $driver->replay($index)
                    : $driver->send($index, (string) $turn['customer']);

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
        }

        return new ScenarioResult($scenario->id, $modelLabel, $repeat, $scenario->language, $scenario->tags, $observations, $checks);
    }
}
