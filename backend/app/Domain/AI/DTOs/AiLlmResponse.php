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
     * @param AiMessage|null $assistantMessage
     * @param string|null $provider
     * @param string|null $model
     * @param array<string, mixed>|null $rawResponse
     * @param int $httpStatus
     * @param int $latencyMs
     */
    public function __construct(
        public readonly ?string $text = null,
        public readonly array $toolCalls = [],
        public readonly ?AiMessage $assistantMessage = null,
        public readonly ?string $provider = null,
        public readonly ?string $model = null,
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
        return in_array((string) $offset, ['text', 'tool_calls', 'assistant_message', 'provider', 'model', 'raw_response', 'http_status', 'latency_ms'], true);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return match ((string) $offset) {
            'text' => $this->text,
            'tool_calls' => array_map(fn (AiToolCallDTO $tc) => $tc->toArray(), $this->toolCalls),
            'assistant_message' => $this->assistantMessage,
            'provider' => $this->provider,
            'model' => $this->model,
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
