<?php

namespace App\Console\Commands;

use App\Domain\AI\Evaluation\CostEstimator;
use App\Domain\AI\Evaluation\EvaluationReport;
use App\Domain\AI\Evaluation\EvaluationRunner;
use App\Domain\AI\Evaluation\EvaluationSandbox;
use App\Domain\AI\Evaluation\ScenarioRepository;
use App\Domain\AI\Evaluation\ScenarioResult;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Runs live-model conversation scenarios through the real bot pipeline in an
 * isolated SQLite sandbox. Only Bedrock calls leave the process.
 */
class RunAiEvaluation extends Command
{
    protected $signature = 'ai:eval
        {--model=* : Bedrock model or inference profile ID (repeatable). Defaults to the configured managed model.}
        {--suite=restaurant : Scenario suite directory}
        {--scenario= : Run a single scenario id}
        {--repeat=1 : Runs per scenario, to measure consistency}
        {--pricing= : JSON pricing file (USD per million tokens) for cost estimates}
        {--anthropic-thinking= : Override Claude thinking mode (adaptive|disabled)}
        {--anthropic-effort= : Override Claude effort (low|medium|high|xhigh|max)}
        {--judge-model= : Bedrock model for the evaluation-only grounding judge}
        {--output= : Report directory}
        {--min-pass-rate= : Release gate, 0 to 1: exit with an error when any model passes a smaller share of scenarios, is blocked, or has a zero-tolerance violation}
        {--allow-zero-tolerance : With --min-pass-rate, do not fail on zero-tolerance violations}';

    protected $description = 'Evaluate live LLM behaviour on scripted multi-turn customer scenarios using real tools and backend state';

    public function handle(ScenarioRepository $repository, EvaluationRunner $runner): int
    {
        EvaluationSandbox::assertSafeEnvironment();

        $models = array_values(array_filter((array) $this->option('model'))) ?: [(string) Config::get('ai.bedrock.managed_model')];
        $repeat = max(1, (int) $this->option('repeat'));
        $runId = now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
        $outputDir = $this->option('output') ?: Config::get('ai.evaluation.output_path').DIRECTORY_SEPARATOR.$runId;

        if ($this->option('anthropic-thinking') !== null) {
            Config::set('ai.bedrock.anthropic.thinking', $this->option('anthropic-thinking'));
        }
        if ($this->option('judge-model') !== null) {
            Config::set('ai.evaluation.judge_model', $this->option('judge-model'));
        }
        if ($this->option('anthropic-effort') !== null) {
            Config::set('ai.bedrock.anthropic.effort', $this->option('anthropic-effort'));
        }

        $scenarios = $repository->load((string) Config::get('ai.evaluation.scenario_path'), (string) $this->option('suite'), $this->option('scenario'));
        $costs = CostEstimator::fromFile($this->option('pricing') ?: Config::get('ai.evaluation.pricing_file'));
        $report = new EvaluationReport($costs);

        $sandbox = new EvaluationSandbox($outputDir.DIRECTORY_SEPARATOR.'sandbox');
        $sandbox->boot();

        $this->info(sprintf('Run %s: %d scenario(s) x %d run(s) x %d model(s)', $runId, count($scenarios), $repeat, count($models)));

        foreach ($models as $model) {
            // The same model drives whichever architecture a scenario targets.
            Config::set('ai.bedrock.managed_model', $model);
            Config::set('agent.kernel.model', $model);
            $this->line("== {$model}");

            foreach ($scenarios as $scenario) {
                for ($run = 1; $run <= $repeat; $run++) {
                    $sandbox->freshDatabase();
                    $result = $runner->run($scenario, $model, $run);

                    // An access failure says nothing about model quality; it is reported as blocked, not scored.
                    if ($reason = $this->accessDenied($result)) {
                        $report->markBlocked($model, $reason);
                        $this->warn("  {$model} blocked: {$reason}");

                        continue 3;
                    }

                    $report->add($result);
                    $this->line(sprintf('  %-48s run %d  %s', $scenario->id, $run, $result->passed() ? 'PASS' : 'FAIL'));
                }
            }
        }

        $metadata = [
            'run_id' => $runId,
            'suite' => $this->option('suite'),
            'models' => $models,
            'repeat' => $repeat,
            'anthropic_thinking' => Config::get('ai.bedrock.anthropic.thinking'),
            'anthropic_effort' => Config::get('ai.bedrock.anthropic.effort'),
            'judge_model' => Config::get('ai.evaluation.judge_model'),
            'region' => Config::get('ai.bedrock.region'),
            'started_at' => now()->toIso8601String(),
        ];

        File::ensureDirectoryExists($outputDir);
        $data = $report->toArray($metadata);
        File::put($outputDir.DIRECTORY_SEPARATOR.'report.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        File::put($outputDir.DIRECTORY_SEPARATOR.'report.md', $report->toMarkdown($metadata));

        $this->newLine();
        $this->line($report->toMarkdown($metadata));
        $this->info("Report written to {$outputDir}");

        if ($this->option('min-pass-rate') !== null) {
            $failures = self::gateFailures($data, (float) $this->option('min-pass-rate'), (bool) $this->option('allow-zero-tolerance'));
            foreach ($failures as $failure) {
                $this->error('RELEASE GATE FAILED: '.$failure);
            }
            if ($failures !== []) {
                return self::FAILURE;
            }
            $this->info('Release gate passed.');
        }

        return self::SUCCESS;
    }

    /**
     * Why this report should stop a release, one line per problem (empty when it passes): a model that
     * passes a smaller share of scenarios than the minimum, a blocked model, or (unless allowed) any
     * zero-tolerance violation.
     *
     * @param  array<string, mixed>  $data  EvaluationReport::toArray()
     * @return list<string>
     */
    public static function gateFailures(array $data, float $minPassRate, bool $allowZeroTolerance = false): array
    {
        $failures = [];
        foreach ((array) ($data['summary'] ?? []) as $model => $summary) {
            if (! empty($summary['blocked'])) {
                $failures[] = "{$model} was blocked ({$summary['blocked']}) and could not be scored.";

                continue;
            }
            $rate = $summary['task_completion_rate'] ?? null;
            if ($rate === null || $rate < $minPassRate) {
                $failures[] = sprintf('%s passed %s of %d scenario runs, below the minimum %s.', $model, $rate === null ? 'none' : number_format($rate * 100, 1).'%', (int) ($summary['scenario_runs'] ?? 0), number_format($minPassRate * 100, 1).'%');
            }
            $violations = count((array) ($summary['zero_tolerance_violations'] ?? []));
            if (! $allowZeroTolerance && $violations > 0) {
                $failures[] = "{$model} has {$violations} zero-tolerance violation(s).";
            }
        }

        return $failures === [] && empty($data['summary']) ? ['The run produced no scored model.'] : $failures;
    }

    /** A model the account cannot invoke is reported as blocked instead of scored as failing. */
    private function accessDenied(ScenarioResult $result): ?string
    {
        $calls = collect($result->turns)->flatMap(fn ($t) => $t->llmCalls);
        if ($calls->isEmpty() || $calls->contains(fn ($c) => $c['status'] === 'success')) {
            return null;
        }

        $denied = $calls->first(fn ($c) => in_array($c['error_code'], ['AccessDeniedException', 'ResourceNotFoundException', 'ValidationException'], true));

        return $denied ? "provider returned {$denied['error_code']} for every call" : null;
    }
}
