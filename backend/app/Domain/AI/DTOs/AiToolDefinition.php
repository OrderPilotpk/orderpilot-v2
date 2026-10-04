<?php

namespace App\Domain\AI\DTOs;

class AiToolDefinition
{
    /**
     * @param string $name
     * @param string $description
     * @param array<string, mixed> $inputSchema
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema = [],
    ) {}

    /** @return array{name: string, description: string, input_schema: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'input_schema' => $this->inputSchema,
        ];
    }
}
