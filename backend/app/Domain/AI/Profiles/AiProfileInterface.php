<?php

namespace App\Domain\AI\Profiles;

use App\Models\Business;

interface AiProfileInterface
{
    /**
     * Vertical identifier or profile key.
     */
    public function getKey(): string;

    /**
     * Allowed tool names for this profile.
     *
     * @return array<int, string>
     */
    public function getAllowedTools(Business $business): array;

    /**
     * Vertical-specific prompt instructions to be merged into system prompt.
     *
     * @param array<string, mixed> $extra
     */
    public function getSystemInstructions(Business $business, array $extra = []): string;
}
