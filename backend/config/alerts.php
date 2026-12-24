<?php

return [
    // Emails about the bot and WhatsApp being broken. On by default only in production, so staging and tests stay quiet.
    'enabled' => filter_var(env('ALERTS_ENABLED', env('APP_ENV') === 'production'), FILTER_VALIDATE_BOOLEAN),

    // One daily summary mail to the same recipients (last 24 hours plus open problems). On by default only in production.
    'digest_enabled' => filter_var(env('ALERTS_DIGEST_ENABLED', env('APP_ENV') === 'production'), FILTER_VALIDATE_BOOLEAN),

    // Comma separated. Empty: every superadmin account.
    'emails' => env('ALERT_EMAILS', ''),

    // INTERNAL AI cost anomaly notices added to the same alert email. Monitoring only: nothing here limits, blocks, delays or
    // charges anything, and none of these numbers is a spending cap. They decide only when the platform owner is TOLD. Costs are
    // OrderPilot's estimate (rate card x FX), never invoice-verified. See docs/billing/AI_COST_MONITORING.md.
    'ai_cost' => [
        'enabled' => filter_var(env('AI_COST_MONITOR_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'window_minutes' => (int) env('AI_COST_WINDOW_MINUTES', 60),
        // A spike is judged against the restaurant's own busiest comparable hour of this many past days...
        'baseline_days' => (int) env('AI_COST_BASELINE_DAYS', 7),
        // ...and only once that history has at least this many distinct hours with managed calls (a new or quiet restaurant is never judged).
        'min_baseline_hours' => (int) env('AI_COST_MIN_BASELINE_HOURS', 24),
        'spike_multiplier' => (float) env('AI_COST_SPIKE_MULTIPLIER', 5),
        // Too few calls in the window is noise, whatever they cost.
        'min_window_calls' => (int) env('AI_COST_MIN_WINDOW_CALLS', 20),
        // One AI run making this many provider calls inside the window.
        'loop_calls_per_run' => (int) env('AI_COST_LOOP_CALLS_PER_RUN', 40),
        // Unresolved cost: at least this many managed calls in the last 24 h, of which at least this share has no resolved cost.
        'unresolved_min_calls' => (int) env('AI_COST_UNRESOLVED_MIN_CALLS', 20),
        'unresolved_ratio' => (float) env('AI_COST_UNRESOLVED_RATIO', 0.25),
        // Calls this young are not judged: pricing and FX conversion run shortly after a call.
        'unresolved_grace_minutes' => (int) env('AI_COST_UNRESOLVED_GRACE_MINUTES', 30),
        // At most this many restaurants/runs are listed per signal per run.
        'max_listed' => (int) env('AI_COST_MAX_LISTED', 5),
    ],
];
