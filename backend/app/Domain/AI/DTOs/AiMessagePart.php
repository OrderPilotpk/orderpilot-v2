<?php

namespace App\Domain\AI\DTOs;

class AiMessagePart
{
    /**
     * @param string $type 'text' | 'audio' | 'image' | 'tool_call' | 'tool_result' | 'reasoning'
     * @param string|null $text
     * @param string|null $mimeType
     * @param string|null $base64Data
     * @param string|null $toolCallId
     * @param string|null $toolName
     * @param array<string, mixed>|null $toolArgs
     * @param mixed $toolResult
     * @param array<string, mixed>|null $providerMetadata
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $text = null,
        public readonly ?string $mimeType = null,
        public readonly ?string $base64Data = null,
        public readonly ?string $toolCallId = null,
        public readonly ?string $toolName = null,
        public readonly ?array $toolArgs = null,
        public readonly mixed $toolResult = null,
        public readonly ?array $providerMetadata = null,
    ) {}

    public static function text(string $text, ?array $providerMetadata = null): self
    {
        return new self(type: 'text', text: $text, providerMetadata: $providerMetadata);
    }

    public static function audio(string $mimeType, string $base64Data, ?array $providerMetadata = null): self
    {
        return new self(type: 'audio', mimeType: $mimeType, base64Data: $base64Data, providerMetadata: $providerMetadata);
    }

    public static function image(string $mimeType, string $base64Data): self
    {
        return new self(type: 'image', mimeType: $mimeType, base64Data: $base64Data);
    }

    /**
     * @param string $name
     * @param array<string, mixed> $args
     * @param string|null $id
     * @param array<string, mixed>|null $providerMetadata
     */
    public static function toolCall(string $name, array $args = [], ?string $id = null, ?array $providerMetadata = null): self
    {
        return new self(type: 'tool_call', toolCallId: $id, toolName: $name, toolArgs: $args, providerMetadata: $providerMetadata);
    }

    /**
     * @param string $name
     * @param mixed $result
     * @param string|null $id
     * @param array<string, mixed>|null $providerMetadata
     */
    public static function toolResult(string $name, mixed $result = [], ?string $id = null, ?array $providerMetadata = null): self
    {
        return new self(type: 'tool_result', toolCallId: $id, toolName: $name, toolResult: $result, providerMetadata: $providerMetadata);
    }

    /**
     * Opaque provider reasoning block. It is never customer-visible and must be
     * returned to the same provider unchanged during a tool-use loop.
     *
     * @param array<string, mixed> $providerBlock
     */
    public static function reasoning(array $providerBlock, string $provider): self
    {
        return new self(type: 'reasoning', providerMetadata: ['provider' => $provider, 'block' => $providerBlock]);
    }
}
