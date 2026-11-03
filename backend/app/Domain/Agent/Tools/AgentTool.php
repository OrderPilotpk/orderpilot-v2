<?php

namespace App\Domain\Agent\Tools;

interface AgentTool
{
    /** Stable tool name exposed to the model. */
    public function name(): string;

    public function description(): string;

    /**
     * JSON-schema subset (OBJECT with typed properties). Arguments are validated
     * against it before execute() runs; unknown properties are rejected.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array;

    public function tier(): ToolTier;

    /** @param  array<string, mixed>  $arguments  Already validated */
    public function execute(array $arguments, ToolContext $context): ToolResult;
}
