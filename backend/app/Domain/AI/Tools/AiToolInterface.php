<?php

namespace App\Domain\AI\Tools;

interface AiToolInterface
{
    /**
     * The tool name matched during function calling.
     */
    public function getName(): string;

    /**
     * Description explaining what the tool does to the LLM.
     */
    public function getDescription(): string;

    /**
     * OpenAPI/Gemini schema definition for tool parameters.
     *
     * @return array<string, mixed>
     */
    public function getParameters(): array;

    /**
     * Execute the tool with arguments and execution context.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function execute(array $args, array $context): array;
}
