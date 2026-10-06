<?php

namespace App\Domain\AI\Data;

class AiSpeechTranscription
{
    public function __construct(
        public readonly string $text,
        public readonly string $provider,
        public readonly string $model,
        public readonly ?string $detectedLanguage = null,
        public readonly ?float $durationSeconds = null,
        public readonly int $latencyMs = 0,
        public readonly ?string $requestId = null,
        public readonly ?int $chunkCount = null,
    ) {}
}
