<?php

namespace Tests\Unit\AI;

use App\Console\Commands\RunAiEvaluation;
use PHPUnit\Framework\TestCase;

/**
 * The release gate turns an evaluation report into pass/fail so a deploy can be stopped by the numbers.
 */
class EvaluationReleaseGateTest extends TestCase
{
    private function report(array $summary): array
    {
        return ['summary' => $summary];
    }

    public function test_a_model_at_or_above_the_minimum_with_no_violations_passes(): void
    {
        $data = $this->report(['haiku' => ['task_completion_rate' => 0.93, 'scenario_runs' => 134, 'zero_tolerance_violations' => []]]);

        $this->assertSame([], RunAiEvaluation::gateFailures($data, 0.90));
        $this->assertSame([], RunAiEvaluation::gateFailures($data, 0.93), 'Exactly the minimum passes.');
    }

    public function test_a_pass_rate_below_the_minimum_fails_with_the_numbers(): void
    {
        $data = $this->report(['haiku' => ['task_completion_rate' => 0.80, 'scenario_runs' => 134, 'zero_tolerance_violations' => []]]);

        $failures = RunAiEvaluation::gateFailures($data, 0.90);

        $this->assertCount(1, $failures);
        $this->assertStringContainsString('80.0%', $failures[0]);
        $this->assertStringContainsString('90.0%', $failures[0]);
        $this->assertStringContainsString('134', $failures[0]);
    }

    public function test_a_zero_tolerance_violation_fails_even_when_the_rate_is_high_unless_allowed(): void
    {
        $data = $this->report(['haiku' => ['task_completion_rate' => 0.99, 'scenario_runs' => 100, 'zero_tolerance_violations' => [['scenario' => 'x']]]]);

        $this->assertCount(1, RunAiEvaluation::gateFailures($data, 0.90));
        $this->assertSame([], RunAiEvaluation::gateFailures($data, 0.90, true));
    }

    public function test_a_blocked_model_and_an_empty_run_fail(): void
    {
        $blocked = $this->report(['x' => ['blocked' => 'provider returned AccessDeniedException for every call']]);
        $this->assertStringContainsString('blocked', RunAiEvaluation::gateFailures($blocked, 0.5)[0]);

        $this->assertSame(['The run produced no scored model.'], RunAiEvaluation::gateFailures(['summary' => []], 0.5));
    }

    public function test_every_model_in_the_run_is_checked(): void
    {
        $data = $this->report([
            'a' => ['task_completion_rate' => 0.95, 'scenario_runs' => 10, 'zero_tolerance_violations' => []],
            'b' => ['task_completion_rate' => 0.50, 'scenario_runs' => 10, 'zero_tolerance_violations' => []],
        ]);

        $failures = RunAiEvaluation::gateFailures($data, 0.90);

        $this->assertCount(1, $failures);
        $this->assertStringStartsWith('b ', $failures[0]);
    }
}
