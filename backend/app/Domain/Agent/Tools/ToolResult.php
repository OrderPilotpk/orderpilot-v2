<?php

namespace App\Domain\Agent\Tools;

final class ToolResult
{
    public const OK = 'ok';

    public const NOT_FOUND = 'not_found';

    public const NOT_CONFIGURED = 'not_configured';

    public const REJECTED = 'rejected';

    public const ERROR = 'error';

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $signals  Non-transactional signals for the host, never shown to the model
     */
    private function __construct(
        public readonly string $status,
        public readonly array $data = [],
        public readonly ?string $message = null,
        public readonly array $signals = [],
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function ok(array $data, array $signals = []): self
    {
        return new self(self::OK, $data, null, $signals);
    }

    public static function notFound(string $message, array $data = []): self
    {
        return new self(self::NOT_FOUND, $data, $message);
    }

    public static function notConfigured(string $message): self
    {
        return new self(self::NOT_CONFIGURED, [], $message);
    }

    public static function rejected(string $message, array $data = []): self
    {
        return new self(self::REJECTED, $data, $message);
    }

    public static function error(string $message): self
    {
        return new self(self::ERROR, [], $message);
    }

    public function succeeded(): bool
    {
        return in_array($this->status, [self::OK, self::NOT_FOUND, self::NOT_CONFIGURED], true);
    }

    /** @return array<string, mixed> */
    public function forModel(): array
    {
        return array_filter([
            'status' => $this->status,
            'message' => $this->message,
            'data' => $this->data === [] ? null : $this->data,
        ], fn ($v) => $v !== null);
    }
}
