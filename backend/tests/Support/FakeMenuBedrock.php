<?php

namespace Tests\Support;

/**
 * A stand-in for the Bedrock runtime client: scripted stream chunks, errors and a Converse answer.
 *
 * Calls without pictures are the text-only enrichment (phase 2) and are scripted apart: $enrichChunks holds the streamed chunks of
 * each enrichment call in turn (a missing entry answers nothing), and they are recorded in $enrichStreamCalls / $enrichConverseCalls,
 * so $streamCalls and $converseCalls keep counting only the reads of pictures.
 */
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

    /** @var list<list<string>> */
    public array $enrichChunks = [];

    public ?\Throwable $enrichStreamError = null;

    /** Breaks the stream of the given enrichment call (0-based) before its chunk at enrichFailAt[1]. @var array{0: int, 1: int}|null */
    public ?array $enrichFailAt = null;

    /** @var list<string> */
    public array $enrichConverseTexts = [];

    public ?\Throwable $enrichConverseError = null;

    public string $enrichStopReason = 'end_turn';

    public array $enrichStreamCalls = [];

    public array $enrichConverseCalls = [];

    public static function isEnrichment(array $params): bool
    {
        foreach ($params['messages'][0]['content'] ?? [] as $block) {
            if (isset($block['image'])) {
                return false;
            }
        }

        return true;
    }

    public function converseStream(array $params): array
    {
        if (self::isEnrichment($params)) {
            $call = count($this->enrichStreamCalls);
            $this->enrichStreamCalls[] = $params;
            if ($this->enrichStreamError) {
                throw $this->enrichStreamError;
            }

            return ['stream' => $this->enrichEvents($call)];
        }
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

    private function enrichEvents(int $call): \Generator
    {
        yield ['messageStart' => ['role' => 'assistant']];
        foreach ($this->enrichChunks[$call] ?? [] as $i => $chunk) {
            if ($this->enrichFailAt === [$call, $i]) {
                throw new \RuntimeException('stream reset');
            }
            if ($this->onEvent) {
                ($this->onEvent)();
            }
            yield ['contentBlockDelta' => ['delta' => ['text' => $chunk], 'contentBlockIndex' => 0]];
        }
        yield ['messageStop' => ['stopReason' => $this->enrichStopReason]];
        yield ['metadata' => ['usage' => ['inputTokens' => 900, 'outputTokens' => 400, 'totalTokens' => 1300]]];
    }

    public function converse(array $params): array
    {
        if (self::isEnrichment($params)) {
            $call = count($this->enrichConverseCalls);
            $this->enrichConverseCalls[] = $params;
            if ($this->enrichConverseError) {
                throw $this->enrichConverseError;
            }

            return [
                'output' => ['message' => ['role' => 'assistant', 'content' => [['text' => (string) ($this->enrichConverseTexts[$call] ?? '')]]]],
                'stopReason' => 'end_turn',
                'usage' => ['inputTokens' => 900, 'outputTokens' => 400, 'totalTokens' => 1300],
                '@metadata' => ['statusCode' => 200],
            ];
        }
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
