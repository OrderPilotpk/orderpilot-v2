<?php

namespace App\Domain\AI\DTOs;

class AiMessage
{
    /**
     * @param string $role 'user' | 'assistant' | 'tool'
     * @param array<int, AiMessagePart> $parts
     */
    public function __construct(
        public readonly string $role,
        public readonly array $parts = [],
    ) {}

    /**
     * @param array<int, AiMessagePart>|AiMessagePart|string $parts
     */
    public static function user(array|AiMessagePart|string $parts): self
    {
        return new self('user', self::normalizeParts($parts));
    }

    /**
     * @param array<int, AiMessagePart>|AiMessagePart|string $parts
     */
    public static function assistant(array|AiMessagePart|string $parts): self
    {
        return new self('assistant', self::normalizeParts($parts));
    }

    /**
     * @param array<int, AiMessagePart>|AiMessagePart $parts
     */
    public static function tool(array|AiMessagePart $parts): self
    {
        return new self('tool', self::normalizeParts($parts));
    }

    /**
     * @param array<int, mixed>|AiMessagePart|string $parts
     * @return array<int, AiMessagePart>
     */
    private static function normalizeParts(array|AiMessagePart|string $parts): array
    {
        if (is_string($parts)) {
            return [AiMessagePart::text($parts)];
        }
        if ($parts instanceof AiMessagePart) {
            return [$parts];
        }

        $result = [];
        foreach ($parts as $p) {
            if (is_string($p)) {
                $result[] = AiMessagePart::text($p);
            } elseif ($p instanceof AiMessagePart) {
                $result[] = $p;
            }
        }

        return $result;
    }
}
