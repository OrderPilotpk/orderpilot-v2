<?php

namespace App\Domain\Chatbot\DTOs;

class TurnPreflightResult
{
    private function __construct(
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly ?string $fallbackReply = null,
        public readonly array $metadata = [],
        public readonly ?\App\Models\WhatsAppConnection $connection = null
    ) {}

    public static function proceed(?\App\Models\WhatsAppConnection $connection = null): self
    {
        return new self('proceed', connection: $connection);
    }

    public static function skip(string $reason): self
    {
        return new self('skip', $reason);
    }

    public static function alertAndFallback(string $reason, string $fallbackReply, array $metadata = []): self
    {
        return new self('alert_and_fallback', $reason, $fallbackReply, $metadata);
    }

    public function shouldProceed(): bool
    {
        return $this->status === 'proceed';
    }

    public function shouldSkip(): bool
    {
        return $this->status === 'skip';
    }

    public function isAlertAndFallback(): bool
    {
        return $this->status === 'alert_and_fallback';
    }
}
