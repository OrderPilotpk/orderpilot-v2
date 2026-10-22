<?php

namespace App\Domain\AI\Evaluation;

use InvalidArgumentException;

final class EvaluationScenario
{
    public const ARCHITECTURE_LEGACY = 'legacy';

    public const ARCHITECTURES = [self::ARCHITECTURE_LEGACY, 'agent_kernel_v1'];

    /**
     * @param  array<int, array{customer: ?string, replay_previous: bool, expect: array<string, mixed>}>  $turns
     * @param  array<string, mixed>  $final
     * @param  array<int, string>  $tags
     */
    private function __construct(
        public readonly string $id,
        public readonly string $suite,
        public readonly string $fixture,
        public readonly string $language,
        public readonly string $title,
        public readonly array $tags,
        public readonly array $turns,
        public readonly array $final,
        public readonly string $architecture = self::ARCHITECTURE_LEGACY,
        /** @var array<string, mixed> Agent config overrides applied for this scenario only */
        public readonly array $config = [],
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, ExpectationEvaluator $evaluator): self
    {
        $id = (string) ($data['id'] ?? '');
        $fail = fn (string $reason) => throw new InvalidArgumentException("Scenario '{$id}': {$reason}");

        if ($id === '') {
            throw new InvalidArgumentException('Scenario is missing an id.');
        }
        foreach (['suite', 'fixture', 'language', 'title'] as $field) {
            if (! is_string($data[$field] ?? null) || trim($data[$field]) === '') {
                $fail("missing '{$field}'.");
            }
        }
        if (empty($data['turns']) || ! is_array($data['turns'])) {
            $fail('must define at least one turn.');
        }

        $turns = [];
        foreach (array_values($data['turns']) as $index => $turn) {
            $replay = (bool) ($turn['replay_previous'] ?? false);
            $customer = $turn['customer'] ?? null;

            if ($replay && $index === 0) {
                $fail('the first turn cannot replay a previous message.');
            }
            if (! $replay && (! is_string($customer) || trim($customer) === '')) {
                $fail("turn {$index} needs customer text or replay_previous.");
            }

            $expect = (array) ($turn['expect'] ?? []);
            $evaluator->assertKnown($expect, "{$id} turn {$index}");

            $turns[] = ['customer' => $replay ? null : $customer, 'replay_previous' => $replay, 'expect' => $expect];
        }

        $final = (array) ($data['final'] ?? []);
        $evaluator->assertKnown($final, "{$id} final");

        $architecture = (string) ($data['architecture'] ?? self::ARCHITECTURE_LEGACY);
        if (! in_array($architecture, self::ARCHITECTURES, true)) {
            $fail("unknown architecture '{$architecture}'.");
        }

        $config = (array) ($data['config'] ?? []);
        foreach (array_keys($config) as $key) {
            if (! str_starts_with((string) $key, 'agent.')) {
                $fail("config override '{$key}' is not allowed; only agent.* keys may be overridden.");
            }
        }

        return new self(
            $id,
            $data['suite'],
            $data['fixture'],
            $data['language'],
            $data['title'],
            array_values(array_map('strval', (array) ($data['tags'] ?? []))),
            $turns,
            $final,
            $architecture,
            $config,
        );
    }
}
