<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolTier;

final class ResolvedCapabilities
{
    /**
     * @param  array<string, Capability>  $capabilities
     * @param  array<string, AgentTool>  $tools
     */
    public function __construct(
        public readonly array $capabilities,
        public readonly array $tools,
    ) {}

    public function tool(string $name): ?AgentTool
    {
        return $this->tools[$name] ?? null;
    }

    /** True when any exposed tool can change backend state. */
    public function canChangeState(): bool
    {
        foreach ($this->tools as $tool) {
            if (in_array($tool->tier(), [ToolTier::Draft, ToolTier::Commit], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    public function toolNames(): array
    {
        return array_keys($this->tools);
    }
}
