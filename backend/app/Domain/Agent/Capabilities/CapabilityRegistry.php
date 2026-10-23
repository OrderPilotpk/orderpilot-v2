<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Tools\ToolTier;
use App\Models\Business;
use Illuminate\Support\Facades\Config;
use LogicException;

class CapabilityRegistry
{
    /** @var array<string, class-string<Capability>|Capability> */
    private array $capabilities;

    /** @param  array<string, class-string<Capability>|Capability>|null  $capabilities */
    public function __construct(?array $capabilities = null)
    {
        $this->capabilities = $capabilities ?? (array) Config::get('agent.capabilities', []);
    }

    /**
     * Capabilities and tools a business may use, filtered to tiers the kernel is
     * allowed to execute. Tools of other tiers are never exposed to the model.
     */
    public function resolve(Business $business): ResolvedCapabilities
    {
        $allowedTiers = array_map(fn ($t) => ToolTier::from($t), (array) Config::get('agent.kernel.allowed_tool_tiers', ['read']));

        $active = [];
        $tools = [];
        foreach ($this->capabilities as $key => $definition) {
            $capability = $definition instanceof Capability ? $definition : app($definition);
            if (! $capability->appliesTo($business)) {
                continue;
            }

            $exposed = [];
            foreach ($capability->tools($business) as $tool) {
                if (! in_array($tool->tier(), $allowedTiers, true)) {
                    continue;
                }
                if (isset($tools[$tool->name()])) {
                    throw new LogicException("Agent tool '{$tool->name()}' is registered by more than one capability.");
                }
                $tools[$tool->name()] = $tool;
                $exposed[] = $tool;
            }

            if ($exposed !== []) {
                $active[$key] = $capability;
            }
        }

        return new ResolvedCapabilities($active, $tools);
    }
}
