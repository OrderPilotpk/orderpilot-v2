<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Tools\AgentTool;
use App\Models\Business;

/**
 * A capability pack: the tools and short guidance a business gets for one area
 * of its operations. Packs decide their own applicability; the kernel never
 * branches on business category.
 */
interface Capability
{
    public function key(): string;

    public function appliesTo(Business $business): bool;

    /** @return array<int, AgentTool> */
    public function tools(Business $business): array;

    /** Short, category-specific guidance appended to the universal instructions. */
    public function guidance(Business $business): string;
}
