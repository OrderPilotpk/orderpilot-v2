<?php

namespace App\Domain\Agent\Integration;

use App\Models\Conversation;
use Illuminate\Support\Facades\Config;

/**
 * Decides which architecture owns a conversation. The kernel handles a
 * conversation only when the feature flag is on AND the conversation is a
 * synthetic test conversation explicitly pinned to the kernel. The choice is
 * stored on the conversation, so it never changes between turns.
 */
final class AgentKernelRouting
{
    public const ARCHITECTURE_KEY = 'agent_architecture';

    public const KERNEL_V1 = 'agent_kernel_v1';

    public static function handles(Conversation $conversation): bool
    {
        return (bool) Config::get('agent.kernel.enabled', false) && self::isPinned($conversation);
    }

    /**
     * A conversation pinned to the kernel is owned by it for good: when the kernel
     * is disabled its turns are suspended rather than handed to the existing bot,
     * which must never act on kernel-owned order state.
     */
    public static function isSuspended(Conversation $conversation): bool
    {
        return ! (bool) Config::get('agent.kernel.enabled', false) && self::isPinned($conversation);
    }

    private static function isPinned(Conversation $conversation): bool
    {
        return $conversation->isTest()
            && (($conversation->metadata ?? [])[self::ARCHITECTURE_KEY] ?? null) === self::KERNEL_V1;
    }

    /** Pin a test conversation to the kernel. Refuses non-test conversations. */
    public static function pin(Conversation $conversation): void
    {
        if (! $conversation->isTest()) {
            throw new \DomainException('Only test conversations can be assigned to the agent kernel in this phase.');
        }

        $conversation->forceFill([
            'metadata' => array_merge($conversation->metadata ?? [], [self::ARCHITECTURE_KEY => self::KERNEL_V1]),
        ])->save();
    }
}
