<?php

namespace App\Domain\AI\DTOs;

use ArrayAccess;

/**
 * @implements ArrayAccess<string, mixed>
 */
class AiLlmResponse implements ArrayAccess
{
    /**
     * @param string|null $text
     * @param array<int, AiToolCallDTO> $toolCalls
     * @param array<string, mixed>|null $rawContent
     * @param array<string, mixed>|null $rawResponse
     * @param int $httpStatus
     * @param int $latencyMs
     */
    public function __construct(
        public readonly ?string $text = null,
        public readonly array $toolCalls = [],
        public readonly ?array $rawContent = null,
        public readonly ?array $rawResponse = null,
        public readonly int $httpStatus = 200,
        public readonly int $latencyMs = 0,
    ) {}

    public function hasToolCalls(): bool
    {
        return !empty($this->toolCalls);
    }

    public function offsetExists(mixed $offset): bool
    {
        return in_array((string) $offset, ['text', 'function_calls', 'tool_calls', 'raw_content', 'raw_response', 'http_status', 'latency_ms'], true);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return match ((string) $offset) {
            'text' => $this->text,
            'function_calls', 'tool_calls' => array_map(fn (AiToolCallDTO $tc) => $tc->toArray(), $this->toolCalls),
            'raw_content' => $this->rawContent,
            'raw_response' => $this->rawResponse,
            'http_status' => $this->httpStatus,
            'latency_ms' => $this->latencyMs,
            default => null,
        };
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        // Immutable DTO
    }

    public function offsetUnset(mixed $offset): void
    {
        // Immutable DTO
    }
}
