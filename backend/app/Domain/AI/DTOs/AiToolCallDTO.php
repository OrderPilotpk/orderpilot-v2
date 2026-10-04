<?php

namespace App\Domain\AI\DTOs;

class AiToolCallDTO
{
    /**
     * @param string $name
     * @param array<string, mixed> $args
     * @param string|null $id
     */
    public function __construct(
        public readonly string $name,
        public readonly array $args = [],
        public readonly ?string $id = null,
    ) {}

    /** @return array{name: string, args: array<string, mixed>, id?: string} */
    public function toArray(): array
    {
        $data = [
            'name' => $this->name,
            'args' => $this->args,
        ];
        if ($this->id !== null) {
            $data['id'] = $this->id;
        }

        return $data;
    }
}
