<?php

namespace App\Domain\AI\DTOs;

use ArrayAccess;
use BadMethodCallException;
use InvalidArgumentException;

class AiEmbeddingResult implements ArrayAccess
{
    /**
     * @param  array<float>  $vector
     */
    public function __construct(
        public readonly array $vector,
        public readonly string $provider,
        public readonly string $model,
        public readonly int $dimension,
    ) {
        if (count($this->vector) !== $this->dimension) {
            throw new InvalidArgumentException("Embedding vector dimension mismatch: expected {$this->dimension}, got ".count($this->vector));
        }
    }

    /**
     * @return array{vector: array<float>, provider: string, model: string, dimension: int}
     */
    public function toArray(): array
    {
        return [
            'vector' => $this->vector,
            'provider' => $this->provider,
            'model' => $this->model,
            'dimension' => $this->dimension,
        ];
    }

    public function offsetExists(mixed $offset): bool
    {
        return in_array($offset, ['vector', 'provider', 'model', 'dimension'], true);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return match ($offset) {
            'vector' => $this->vector,
            'provider' => $this->provider,
            'model' => $this->model,
            'dimension' => $this->dimension,
            default => null,
        };
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new BadMethodCallException('AiEmbeddingResult DTO is immutable.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new BadMethodCallException('AiEmbeddingResult DTO is immutable.');
    }
}
