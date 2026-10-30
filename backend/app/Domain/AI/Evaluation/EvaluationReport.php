<?php

namespace App\Domain\AI\Evaluation;

class EvaluationReport
{
    /** @var array<int, ScenarioResult> */
    private array $results = [];

    /** @var array<string, string> model => reason */
    private array $blocked = [];

    public function __construct(private readonly CostEstimator $costs) {}

    public function add(ScenarioResult $result): void
    {
        $this->results[] = $result;
    }

    public function markBlocked(string $model, string $reason): void
    {
        $this->blocked[$model] = $reason;
    }

    /** @return array<int, ScenarioResult> */
    public function results(): array
    {
        return $this->results;
    }

    /** @return array<string, array<string, mixed>> */
    public function summary(): array
    {
        $byModel = [];
        foreach ($this->results as $result) {
            $byModel[$result->model][] = $result;
        }

        $summary = [];
        foreach ($byModel as $model => $results) {
            $summary[$model] = $this->summarize($model, $results);
        }
        foreach ($this->blocked as $model => $reason) {
            $summary[$model] = ($summary[$model] ?? []) + ['blocked' => $reason];
        }

        return $summary;
    }

    /** @param array<int, ScenarioResult> $results */
    private function summarize(string $model, array $results): array
    {
        $categories = [];
        $violations = [];
        $latencies = [];
        $llmCalls = 0;
        $turns = 0;
        $tokens = ['input' => 0, 'output' => 0, 'cached_input' => 0, 'cache_write' => 0];
        $stopReasons = [];
        $paths = [];
        $harnessErrors = 0;
        $failedProviderCalls = 0;

        foreach ($results as $result) {
            if ($result->harnessError !== null) {
                $harnessErrors++;
            }
            foreach ($result->checks as $check) {
                $categories[$check->category][$check->status] = ($categories[$check->category][$check->status] ?? 0) + 1;
                if ($check->failed() && $check->zeroTolerance) {
                    $violations[] = ['scenario' => $result->scenarioId, 'repeat' => $result->repeat, 'turn' => $check->turn, 'assertion' => $check->assertion, 'detail' => $check->detail];
                }
            }
            foreach ($result->turns as $turn) {
                $turns++;
                $latencies[] = $turn->latencyMs;
                $paths[$turn->path] = ($paths[$turn->path] ?? 0) + 1;
                foreach ($turn->llmCalls as $call) {
                    $llmCalls++;
                    $tokens['input'] += $call['input_tokens'];
                    $tokens['output'] += $call['output_tokens'];
                    $tokens['cached_input'] += $call['cached_input_tokens'];
                    $tokens['cache_write'] += $call['cache_write_input_tokens'] ?? 0;
                    $reason = (string) ($call['stop_reason'] ?? 'unknown');
                    $stopReasons[$reason] = ($stopReasons[$reason] ?? 0) + 1;
                    if ($call['status'] !== 'success') {
                        $failedProviderCalls++;
                    }
                }
            }
        }

        $accuracy = [];
        foreach ($categories as $category => $counts) {
            $pass = $counts[CheckResult::PASS] ?? 0;
            $fail = $counts[CheckResult::FAIL] ?? 0;
            $accuracy[$category] = [
                'pass' => $pass,
                'fail' => $fail,
                'not_applicable' => $counts[CheckResult::NOT_APPLICABLE] ?? 0,
                'rate' => $pass + $fail > 0 ? round($pass / ($pass + $fail), 4) : null,
            ];
        }

        $passed = count(array_filter($results, fn (ScenarioResult $r) => $r->passed()));
        $cost = $this->costs->estimateUsd($model, $tokens['input'], $tokens['output'], $tokens['cached_input'], $tokens['cache_write']);

        return [
            'scenario_runs' => count($results),
            'scenarios_passed' => $passed,
            'task_completion_rate' => count($results) > 0 ? round($passed / count($results), 4) : null,
            'zero_tolerance_violations' => $violations,
            'accuracy_by_category' => $accuracy,
            'turns' => $turns,
            'turn_paths' => $paths,
            'llm_calls' => $llmCalls,
            'llm_calls_per_turn' => $turns > 0 ? round($llmCalls / $turns, 2) : null,
            'failed_provider_calls' => $failedProviderCalls,
            'stop_reasons' => $stopReasons,
            'latency_ms' => ['p50' => self::percentile($latencies, 50), 'p95' => self::percentile($latencies, 95), 'max' => $latencies === [] ? null : max($latencies)],
            'tokens' => $tokens,
            'estimated_cost_usd' => $cost,
            'cost_status' => $cost === null ? 'unpriced' : 'estimated',
            'harness_errors' => $harnessErrors,
        ];
    }

    private static function percentile(array $values, int $p): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $index = (int) ceil(($p / 100) * count($values)) - 1;

        return $values[max(0, min($index, count($values) - 1))];
    }

    /** @return array<string, mixed> */
    public function toArray(array $runMetadata = []): array
    {
        return [
            'run' => $runMetadata,
            'summary' => $this->summary(),
            'results' => array_map(fn (ScenarioResult $r) => $r->toArray(), $this->results),
        ];
    }

    public function toMarkdown(array $runMetadata = []): string
    {
        $lines = ['# AI evaluation report', ''];
        foreach ($runMetadata as $key => $value) {
            $lines[] = "- **{$key}**: ".(is_scalar($value) ? $value : json_encode($value));
        }
        $lines[] = '';

        foreach ($this->summary() as $model => $s) {
            $lines[] = "## {$model}";
            if (isset($s['blocked'])) {
                $lines[] = "**Blocked:** {$s['blocked']}";
                $lines[] = '';
                if (! isset($s['scenario_runs'])) {
                    continue;
                }
            }
            $lines[] = '';
            $lines[] = '| Metric | Value |';
            $lines[] = '|---|---|';
            $lines[] = "| Scenarios passed | {$s['scenarios_passed']} / {$s['scenario_runs']} |";
            $lines[] = '| Zero-tolerance violations | '.count($s['zero_tolerance_violations']).' |';
            foreach ($s['accuracy_by_category'] as $category => $a) {
                $rate = $a['rate'] === null ? 'n/a' : round($a['rate'] * 100, 1).'%';
                $lines[] = "| {$category} checks | {$rate} ({$a['pass']} pass / {$a['fail']} fail / {$a['not_applicable']} n/a) |";
            }
            $lines[] = "| Turn latency p50 / p95 | {$s['latency_ms']['p50']} / {$s['latency_ms']['p95']} ms |";
            $lines[] = "| LLM calls per turn | {$s['llm_calls_per_turn']} |";
            $lines[] = "| Tokens in / out / cached | {$s['tokens']['input']} / {$s['tokens']['output']} / {$s['tokens']['cached_input']} |";
            $lines[] = '| Cache-write tokens | '.($s['tokens']['cache_write'] ?? 0).' |';
            $lines[] = '| Estimated cost | '.($s['estimated_cost_usd'] === null ? 'unpriced' : '$'.$s['estimated_cost_usd']).' |';
            $lines[] = "| Harness errors | {$s['harness_errors']} |";
            $lines[] = '';
        }

        $lines[] = '## Scenario results';
        $lines[] = '';
        $lines[] = '| Scenario | Model | Run | Result | Failed checks |';
        $lines[] = '|---|---|---|---|---|';
        foreach ($this->results as $r) {
            $failed = array_map(
                fn (CheckResult $c) => ($c->turn !== null ? "t{$c->turn}:" : 'final:').$c->assertion.($c->zeroTolerance ? ' (ZT)' : ''),
                array_filter($r->checks, fn (CheckResult $c) => $c->failed())
            );
            if ($r->harnessError !== null) {
                $failed[] = 'harness: '.$r->harnessError;
            }
            $lines[] = "| {$r->scenarioId} | {$r->model} | {$r->repeat} | ".($r->passed() ? 'PASS' : 'FAIL').' | '.str_replace('|', '/', implode(', ', $failed)).' |';
        }

        return implode("\n", $lines)."\n";
    }
}
