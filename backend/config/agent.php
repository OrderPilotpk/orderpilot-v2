<?php

use App\Domain\Agent\Capabilities\BusinessProfileCapability;
use App\Domain\Agent\Capabilities\KnowledgeCapability;
use App\Domain\Agent\Capabilities\RestaurantMenuCapability;
use App\Domain\Agent\Capabilities\StaffFollowUpCapability;

return [
    /*
    |--------------------------------------------------------------------------
    | Universal Agent Kernel (Phase 1: informational, read-only)
    |--------------------------------------------------------------------------
    |
    | Disabled by default. When enabled, only test conversations explicitly
    | marked with metadata.agent_architecture = "agent_kernel_v1" are handled by
    | the kernel; every other conversation stays on the existing bot.
    |
    */
    'kernel' => [
        'enabled' => (bool) env('AGENT_KERNEL_ENABLED', false),

        // Managed-mode model for kernel conversations only. Business API (BYOK)
        // tenants keep their own configured provider model.
        'model' => env('AGENT_KERNEL_MODEL', 'global.anthropic.claude-sonnet-5-5'),

        // Tool tiers the kernel may expose and execute. Draft/commit tiers are
        // reserved for backend-owned transactions and are not enabled in Phase 1.
        'allowed_tool_tiers' => ['read', 'signal'],

        'max_tool_steps' => (int) env('AGENT_KERNEL_MAX_TOOL_STEPS', 4),
        'max_tool_calls_per_step' => 4,
        'max_tool_result_chars' => 12000,
        'history_messages' => 12,
        'owner_instruction_chars' => 1500,

        'fallback_reply' => "Sorry, I couldn't help with that just now. Our team will get back to you shortly.\nMaazrat, abhi yeh mumkin nahi ho saka. Hamari team jald aap se rabta karegi.",
    ],

    /*
    | Capability packs. Each pack decides for itself whether it applies to a
    | business and contributes its own tools and guidance; the kernel never
    | references a business category directly.
    */
    'capabilities' => [
        'business_profile' => BusinessProfileCapability::class,
        'knowledge' => KnowledgeCapability::class,
        'staff_follow_up' => StaffFollowUpCapability::class,
        'restaurant_menu' => RestaurantMenuCapability::class,
    ],
];
