<?php

namespace App\Domain\AI\Contracts;

use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiToolDefinition;
use App\Domain\AI\Metering\AiProviderCallContext;

interface AiLlmClient
{
    /**
     * Generate content using provider-neutral structures.
     *
     * @param array<int, AiMessage|array<string, mixed>> $messages
     * @param array<int, AiToolDefinition|array<string, mixed>> $tools
     * @param string|null $systemInstruction
     * @param AiProviderCallContext|null $meteringContext
     * @return AiLlmResponse
     */
    public function generateContent(
        array $messages,
        array $tools = [],
        ?string $systemInstruction = null,
        ?AiProviderCallContext $meteringContext = null,
    ): AiLlmResponse;

    public function getModel(): string;
}
