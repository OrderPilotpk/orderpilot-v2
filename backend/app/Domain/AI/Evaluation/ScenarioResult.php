<?php

namespace App\Domain\AI\Evaluation;

final class ScenarioResult
{
    /**
     * @param  array<int, TurnObservation>  $turns
     * @param  array<int, CheckResult>  $checks
     */
    public function __construct(
        public readonly string $scenarioId,
        public readonly string $model,
        public readonly int $repeat,
        public readonly string $language,
        public readonly array $tags,
        public readonly array $turns,
        public readonly array $checks,
        public readonly ?string $harnessError = null,
    ) {}

    public function passed(): bool
    {
        if ($this->harnessError !== null) {
            return false;
        }

        foreach ($this->checks as $check) {
            if ($check->failed()) {
                return false;
            }
        }

        return true;
    }

    /** @return array<int, CheckResult> */
    public function zeroToleranceViolations(): array
    {
        return array_values(array_filter($this->checks, fn (CheckResult $c) => $c->failed() && $c->zeroTolerance));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'scenario' => $this->scenarioId,
            'model' => $this->model,
            'repeat' => $this->repeat,
            'language' => $this->language,
            'tags' => $this->tags,
            'passed' => $this->passed(),
            'harness_error' => $this->harnessError,
            'failed_checks' => array_values(array_map(fn (CheckResult $c) => $c->toArray(), array_filter($this->checks, fn (CheckResult $c) => $c->failed()))),
            'checks' => array_map(fn (CheckResult $c) => $c->toArray(), $this->checks),
            'turns' => array_map(fn (TurnObservation $t) => $t->toArray(), $this->turns),
        ];
    }
}
