<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'whatsapp_gateway' => [
        'url' => env('BAILEYS_GATEWAY_URL', 'http://localhost:3001'),
        'secret' => env('GATEWAY_SECRET'),
        // Retention, in days: audit events (14), failed audit events (90), message text and voice data (90).
        'event_retention_days' => (int) env('WHATSAPP_EVENT_RETENTION_DAYS', 14),
        'failed_event_retention_days' => (int) env('WHATSAPP_FAILED_EVENT_RETENTION_DAYS', 90),
        'message_retention_days' => (int) env('MESSAGE_RETENTION_DAYS', 90),
    ],

    'internal_api_secret' => env('INTERNAL_API_SECRET'),


    'support' => [
        // OrderPilot's own WhatsApp number for restaurants and visitors to reach us (the admin can change it in Platform Settings).
        'whatsapp' => env('SUPPORT_WHATSAPP'),
    ],

    // WhatsApp Web (QR / Baileys) is opt-in: only a restaurant a SuperAdmin switched it on for may use it (Meta is the default).
    // Leave this true. It exists only so the test suite's older messaging tests, which assume the QR transport, can run without it.
    'baileys' => [
        'requires_opt_in' => (bool) env('BAILEYS_REQUIRES_OPT_IN', true),
    ],

    // Brevo (e-mail provider) webhook: the shared secret Brevo sends in the X-Webhook-Secret header. Empty means the webhook route is off.
    'brevo' => [
        'webhook_secret' => env('BREVO_WEBHOOK_SECRET', ''),
    ],

    'meta' => [
        // No built-in default: the app must be the one this environment's secrets belong to (a wrong default made the
        // sign-in code and the server disagree about the app, so connecting never worked on its own).
        'app_id' => env('META_APP_ID'),
        // The Embedded Signup configuration of that app (Meta developer dashboard). Optional only for the original app.
        'embedded_signup_config_id' => env('META_EMBEDDED_SIGNUP_CONFIG_ID'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
        'app_secret' => env('META_APP_SECRET'),
        'system_user_token' => env('META_SYSTEM_USER_TOKEN'),
        // "typing…" shown to the customer while the bot works on the reply (set false to switch it off).
        'typing_indicator' => filter_var(env('META_TYPING_INDICATOR', true), FILTER_VALIDATE_BOOLEAN),
        // Keep the billing facts (pricing/conversation classification, no content) of signed status webhooks in
        // whatsapp_message_billing_events. Capture only: nothing is priced or charged. Off until the table is migrated.
        'billing_capture_enabled' => filter_var(env('META_BILLING_CAPTURE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // Phase 5: how long captured billing facts are kept (days), then pruned daily (whatsapp:prune-billing-events). Bounded by
        // design: 400 days covers a billing year plus reconciliation. PROPOSED value, needs privacy sign-off; min 30.
        'billing_capture_retention_days' => max(30, (int) env('META_BILLING_CAPTURE_RETENTION_DAYS', 400)),
        // Phase 5: free delivered SERVICE messages per WhatsApp business number per calendar month (Meta rule from
        // 2026-10-01, plan §6.1). Used for visibility and cross-checking; Meta's own billable flag is the evidence.
        'free_service_messages_per_number_month' => (int) env('META_FREE_SERVICE_MESSAGES_PER_NUMBER_MONTH', 1000),
    ],
];

