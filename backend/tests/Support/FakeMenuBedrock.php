<?php

namespace Tests\Support;

/** A stand-in for the Bedrock runtime client: scripted stream chunks, errors and a Converse answer. */
class FakeMenuBedrock
{
    /** @var list<string> */
    public array $chunks = [];

    public ?\Throwable $streamError = null;

    public ?int $failAt = null;

    public ?string $converseText = null;

    public ?\Throwable $converseError = null;

    public string $stopReason = 'end_turn';

    public ?\Closure $onEvent = null;

    public array $streamCalls = [];

    public array $converseCalls = [];

    public function converseStream(array $params): array
    {
        $this->streamCalls[] = $params;
        if ($this->streamError) {
            throw $this->streamError;
        }

        return ['stream' => $this->events()];
    }

    private function events(): \Generator
    {
        yield ['messageStart' => ['role' => 'assistant']];
        foreach ($this->chunks as $i => $chunk) {
            if ($this->failAt === $i) {
                throw new \RuntimeException('stream reset');
            }
            if ($this->onEvent) {
                ($this->onEvent)();
            }
            yield ['contentBlockDelta' => ['delta' => ['text' => $chunk], 'contentBlockIndex' => 0]];
        }
        yield ['messageStop' => ['stopReason' => $this->stopReason]];
        yield ['metadata' => ['usage' => ['inputTokens' => 1600, 'outputTokens' => 120, 'totalTokens' => 1720]]];
    }

    public function converse(array $params): array
    {
        $this->converseCalls[] = $params;
        if ($this->converseError) {
            throw $this->converseError;
        }

        return [
            'output' => ['message' => ['role' => 'assistant', 'content' => [['text' => (string) $this->converseText]]]],
            'stopReason' => 'end_turn',
            'usage' => ['inputTokens' => 1600, 'outputTokens' => 300, 'totalTokens' => 1900],
            '@metadata' => ['statusCode' => 200],
        ];
    }
}
