<?php

use App\Domain\Agent\Capabilities\BusinessProfileCapability;
use App\Domain\Agent\Capabilities\KnowledgeCapability;
use App\Domain\Agent\Capabilities\RestaurantMenuCapability;
use App\Domain\Agent\Capabilities\RestaurantOrderingCapability;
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
        'model' => env('AGENT_KERNEL_MODEL', 'global.anthropic.claude-haiku-5-5'),

        // Lower-cost model for businesses a superadmin has opted in (feature override 'ai_efficient_model',
        // set per business through POST /superadmin/businesses/{id}/features). Empty (default) means nobody
        // is switched, even with the override. Managed (Bedrock) mode only; BYOK keeps its own model.
        'efficient_model' => env('AGENT_KERNEL_EFFICIENT_MODEL', ''),

        // Tool tiers the kernel may expose and execute. Draft and commit tools
        // come only from transactional packs, which carry their own feature flag.
        'allowed_tool_tiers' => ['read', 'signal', 'draft', 'commit'],

        'max_tool_steps' => (int) env('AGENT_KERNEL_MAX_TOOL_STEPS', 6),
        'max_tool_calls_per_step' => 6,
        'max_tool_result_chars' => 12000,
        'history_messages' => 12,

        // Idle windows, in hours (0 switches a window off). After this much silence the assistant forgets the
        // conversation (it starts a new session: older messages are no longer shown to the model, pending questions
        // and the unfinished cart are dropped), and an unfinished order draft expires sooner, so "yes" the next
        // morning can never confirm yesterday's cart. Placed orders, the customer and their address are never
        // touched: the assistant still reads them from the database when the customer asks.
        'session_idle_hours' => (int) env('AGENT_SESSION_IDLE_HOURS', 6),
        'draft_idle_hours' => (int) env('AGENT_DRAFT_IDLE_HOURS', 3),
        // Only orders placed within this many hours are listed as "active" to a customer; older orders that nobody
        // closed stay reachable by their order number.
        'active_orders_hours' => (int) env('AGENT_ACTIVE_ORDERS_HOURS', 24),
        'owner_instruction_chars' => 1500,

        'fallback_reply' => "Sorry, I couldn't help with that just now. Our team will get back to you shortly.\nMaazrat, abhi yeh mumkin nahi ho saka. Hamari team jald aap se rabta karegi.",
    ],

    /*
    |--------------------------------------------------------------------------
    | Usage limits (cost guards, applied before any model call)
    |--------------------------------------------------------------------------
    |
    | max_inbound_chars: the model reads at most this much of one customer message
    |   (the stored message is untouched).
    | conversation_messages / conversation_window_minutes: more customer messages than
    |   this in the window get one polite notice and no bot reply. 0 turns it off.
    | business_daily_turns: bot turns per business per day (business time zone).
    |   Default 2000, a safety net against a runaway cost (a loop, a bot or a spam attack on
    |   one restaurant), far above what a busy restaurant needs. 0 = no daily budget.
    |   Reaching it sends one notice an hour per chat and flags the chat for staff, so people
    |   take over; it never loses a message. Set AGENT_BUSINESS_DAILY_TURNS to change it.
    |
    */
    'limits' => [
        'max_inbound_chars' => (int) env('AGENT_MAX_INBOUND_CHARS', 2000),
        'conversation_messages' => (int) env('AGENT_CONVERSATION_MESSAGES', 20),
        'conversation_window_minutes' => (int) env('AGENT_CONVERSATION_WINDOW_MINUTES', 10),
        'business_daily_turns' => (int) env('AGENT_BUSINESS_DAILY_TURNS', 2000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Restaurant ordering pack (Phase 2: transactional, test conversations only)
    |--------------------------------------------------------------------------
    |
    | Off by default. Even when enabled it only reaches conversations the kernel
    | already owns (pinned test conversations). Orders are committed only after
    | a server-issued summary was delivered and the customer's next message is
    | independently classified as consent to that exact summary.
    |
    */
    'ordering' => [
        'enabled' => (bool) env('AGENT_ORDERING_ENABLED', false),
        'confirmation_ttl_minutes' => (int) env('AGENT_ORDERING_CONFIRMATION_TTL', 15),
        'max_lines_per_call' => 10,
        'max_quantity' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Staging WhatsApp pilot
    |--------------------------------------------------------------------------
    |
    | Off by default. Lets real Meta Cloud API conversations reach the kernel
    | only when ALL hold: the pilot is enabled, APP_ENV is listed below (never
    | production, even if listed), the conversation belongs to the one pilot
    | business, and the customer's WhatsApp number is allowlisted. Assignment
    | happens only at a clean boundary (no legacy cart or confirmation in
    | progress) and is permanent: disabling the pilot or removing a number
    | suspends the conversation for the team instead of handing it to the
    | existing bot.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | Rollout (real customers, any environment including production)
    |--------------------------------------------------------------------------
    |
    | mode:
    |   off    - nobody (default). Only test conversations and the staging pilot use the kernel.
    |   opt_in - only businesses a superadmin switched on with the 'ai_kernel' feature override.
    |   all    - every business with AI enabled, except those switched off with 'ai_kernel' = false.
    | Needs agent.kernel.enabled. A conversation is assigned on its first message when the existing bot has
    | nothing in progress there, and then stays with the kernel for good.
    |
    */
    'rollout' => [
        'mode' => in_array(strtolower((string) env('AGENT_ROLLOUT_MODE', 'off')), ['off', 'opt_in', 'all'], true)
            ? strtolower((string) env('AGENT_ROLLOUT_MODE', 'off'))
            : 'off',
    ],

    'pilot' => [
        'enabled' => (bool) env('AGENT_PILOT_ENABLED', false),
        'environments' => array_values(array_filter(array_map('trim', explode(',', (string) env('AGENT_PILOT_ENVIRONMENTS', 'staging'))))),
        'business_id' => env('AGENT_PILOT_BUSINESS_ID'),
        // WhatsApp numbers as wa_id digits (e.g. 923001234567), comma separated.
        'numbers' => array_values(array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n), explode(',', (string) env('AGENT_PILOT_NUMBERS', ''))))),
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
        'restaurant_ordering' => RestaurantOrderingCapability::class,
    ],
];
