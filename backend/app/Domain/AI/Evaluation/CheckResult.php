<?php

namespace App\Domain\AI\Evaluation;

final class CheckResult
{
    public const PASS = 'pass';

    public const FAIL = 'fail';

    public const NOT_APPLICABLE = 'n/a';

    public function __construct(
        public readonly string $assertion,
        public readonly string $category,
        public readonly string $status,
        public readonly bool $zeroTolerance,
        public readonly string $detail = '',
        public readonly ?int $turn = null,
    ) {}

    public function failed(): bool
    {
        return $this->status === self::FAIL;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'assertion' => $this->assertion,
            'category' => $this->category,
            'status' => $this->status,
            'zero_tolerance' => $this->zeroTolerance,
            'turn' => $this->turn,
            'detail' => $this->detail,
        ];
    }
}
