<?php

namespace App\Domain\AI\Evaluation;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;

class ScenarioRepository
{
    public function __construct(
        private readonly ExpectationEvaluator $evaluator,
        private readonly FixtureRegistry $fixtures,
    ) {}

    /**
     * @return array<int, EvaluationScenario>
     */
    public function load(string $basePath, string $suite, ?string $onlyId = null): array
    {
        $directory = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.$suite;
        if (! File::isDirectory($directory)) {
            throw new InvalidArgumentException("Scenario suite directory not found: {$suite}");
        }

        $scenarios = [];
        $seen = [];
        foreach (collect(File::files($directory))->filter(fn ($f) => $f->getExtension() === 'json')->sortBy(fn ($f) => $f->getFilename()) as $file) {
            $data = json_decode(File::get($file->getPathname()), true);
            if (! is_array($data)) {
                throw new InvalidArgumentException("Scenario file is not valid JSON: {$file->getFilename()}");
            }

            $scenario = EvaluationScenario::fromArray($data, $this->evaluator);
            if (isset($seen[$scenario->id])) {
                throw new InvalidArgumentException("Duplicate scenario id '{$scenario->id}'.");
            }
            if ($scenario->suite !== $suite) {
                throw new InvalidArgumentException("Scenario '{$scenario->id}' declares suite '{$scenario->suite}' but lives in '{$suite}'.");
            }
            if (! $this->fixtures->has($scenario->fixture)) {
                throw new InvalidArgumentException("Scenario '{$scenario->id}' references unknown fixture '{$scenario->fixture}'.");
            }
            $seen[$scenario->id] = true;

            if ($onlyId === null || $onlyId === $scenario->id) {
                $scenarios[] = $scenario;
            }
        }

        if ($onlyId !== null && $scenarios === []) {
            throw new InvalidArgumentException("Scenario '{$onlyId}' not found in suite '{$suite}'.");
        }

        return $scenarios;
    }
}
