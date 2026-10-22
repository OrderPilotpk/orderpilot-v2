<?php

namespace App\Domain\Agent;

final class AgentTurnResult
{
    /**
     * @param  array<int, array{name: string, status: string, arguments: array<string, mixed>, result?: array<string, mixed>}>  $toolCalls
     * @param  array<string, array<int, string>>  $signals
     */
    public function __construct(
        public readonly string $reply,
        public readonly array $toolCalls,
        public readonly int $modelCalls,
        public readonly ?string $stopReason,
        public readonly ?string $failure = null,
        public readonly array $signals = [],
        public readonly ?string $provider = null,
        public readonly ?string $model = null,
    ) {}

    public function failed(): bool
    {
        return $this->failure !== null;
    }

    /** @return array<int, string> */
    public function toolNames(): array
    {
        return array_values(array_unique(array_map(fn (array $c) => $c['name'], $this->toolCalls)));
    }
}
