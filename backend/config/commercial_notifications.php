<?php

/*
| B2 PAYG billing notifications (trial notices first). OFF by default: with mode `off` nothing is detected, recorded or sent.
| `observe` records events (and a recipient snapshot) for SuperAdmin shadow review but creates no delivery and shows nothing to
| owners; `on` records and delivers. An event recorded in `observe` is NEVER delivered after the mode becomes `on`.
|
| Every wording, recipient, timing and transport choice below is a PLACEHOLDER awaiting product approval (plan D2-D5, D13, D14);
| this configuration does not approve any of them. Real email additionally needs `email_enabled` AND a real mail transport.
*/
return [
    'mode' => env('COMMERCIAL_PAYG_NOTIFICATIONS_MODE', 'off'),

    // Shown in the e-mails as the place to write to. It must be a mailbox that is read.
    'support_email' => env('SUPPORT_EMAIL', 'contact@orderpilot.pk'),

    // No real email until the sender/transport is approved (D13). Off: email deliveries are recorded as suppressed.
    'email_enabled' => filter_var(env('COMMERCIAL_PAYG_NOTIFICATIONS_EMAIL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Delivery state machine (plan §3.8). Lease must exceed the transport timeout.
    'lease_seconds' => (int) env('COMMERCIAL_PAYG_NOTIFICATIONS_LEASE_SECONDS', 300),
    'max_attempts' => (int) env('COMMERCIAL_PAYG_NOTIFICATIONS_MAX_ATTEMPTS', 6),
    'backoff_seconds' => [60, 300, 1800, 7200, 21600],
    'mode_recheck_seconds' => 300,
    'batch' => 50,                  // at most this many delivery jobs are dispatched per sweep
    'dispatch_hold_seconds' => 300, // a dispatched delivery is not re-dispatched for this long (a lost job is re-dispatched after it)
    'queue' => env('COMMERCIAL_PAYG_NOTIFICATIONS_QUEUE', 'default'),
    // Retention policy (decision D14, approved 400 days). REPORTING ONLY: no purge exists; see docs/billing/B2_NOTIFICATION_RETENTION.md.
    'retention_days' => (int) env('COMMERCIAL_PAYG_NOTIFICATIONS_RETENTION_DAYS', 400),
    // Wallet notices (QA T34: D1 spend thresholds, D10 insufficient wallet). OFF by default and separate from the mode: the T34
    // customer wording is PROVISIONAL (not approved), so nothing wallet-related is recorded or shown until this is switched on.
    'wallet' => [
        'enabled' => filter_var(env('COMMERCIAL_PAYG_WALLET_NOTICES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'high_threshold_percent' => (int) env('COMMERCIAL_PAYG_WALLET_HIGH_THRESHOLD_PERCENT', 75),   // the second spend warning (the first is 50 %); owner decision 5 Dec 2026
        'spend_relevant_hours' => 24,          // a spend-threshold notice is cancelled, not sent, after this long (provisional)
        'insufficient_cooldown_hours' => 24,   // no second insufficient-wallet notice within this long (provisional, anti-flapping)
    ],
    // Access lifecycle notices (healthy -> grace -> paused -> healthy). OFF by default, independent of the mode and of the wallet
    // switch. Wording is PROVISIONAL (D6 unapproved); the grace-ending-soon reminder (D7) is NOT implemented.
    'access' => [
        'enabled' => filter_var(env('COMMERCIAL_PAYG_ACCESS_NOTICES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'lookback_hours' => 48,   // only transitions this recent are noticed (provisional, unapproved): enabling never replays history
    ],
    // Meta service-message allowance notices (decision D9: 80 % / 100 % of the per-number monthly reference allowance). OFF by default,
    // independent of the mode and of the other switches. Wording is PROVISIONAL. The allowance itself is services.meta.free_service_messages_per_number_month
    // and must be reconfirmed against Meta before activation. The billing month is the WABA's MESSAGING ACCOUNT TIMEZONE month; the
    // repository stores no WABA timezone, so `waba_timezones` is an OPERATOR-ATTESTED map { "<meta_waba_id>": "<IANA zone>" } (JSON in the
    // env var) that is EMPTY by default: with no entry for a WABA every customer notice for its numbers fails closed.
    'meta' => [
        'enabled' => filter_var(env('COMMERCIAL_PAYG_META_NOTICES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'billing_hub_url' => 'https://business.facebook.com/latest/billing_hub/payment_methods/',   // where an owner adds the payment method on Meta
        'waba_timezones' => (array) (json_decode((string) env('COMMERCIAL_PAYG_META_WABA_TIMEZONES', '{}'), true) ?: []),
    ],
    // Onboarding e-mails (welcome, day 1, day 3, day 7): optional kinds that move a new restaurant towards its first order. OFF by default,
    // independent of the other switches. Restaurants approved before `start_at` get nothing (enabling never replays history). A mail is sent
    // only between `window_start_hour` and `window_end_hour` in the restaurant's time zone and never later than `grace_hours` after it was due.
    // Wording is PROVISIONAL.
    'onboarding' => [
        'enabled' => filter_var(env('COMMERCIAL_ONBOARDING_NOTICES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'start_at' => env('COMMERCIAL_ONBOARDING_START_AT'),
        'window_start_hour' => 9,
        'window_end_hour' => 20,
        'grace_hours' => 24,
    ],
    // Security e-mails (password changed, WhatsApp disconnected from the dashboard). Required mails (no unsubscribe), OFF by default and
    // independent of the other switches; they also need `email_enabled`. Wording is PROVISIONAL.
    'security' => [
        'enabled' => filter_var(env('COMMERCIAL_SECURITY_NOTICES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // WhatsApp connection notice (EMAIL ONLY): a connection that used to work and has stayed disconnected for `min_minutes`. OFF by default,
    // independent of the mode and of the other switches. Wording is PROVISIONAL. `lookback_hours`: enabling never replays old disconnects.
    'connection' => [
        'enabled' => filter_var(env('COMMERCIAL_PAYG_CONNECTION_NOTICES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'min_minutes' => 30,
        'lookback_hours' => 24,
    ],
    'completeness_days' => 7,
    'completeness_chunk' => 200,

    // Trial notices (plan §3.4 A, instant-based; approved, decision D5): D-4 then D-2 before trial_ends_at; the
    // "ended" notice stays relevant for this many hours after the end and is never sent later.
    'trial' => [
        'd4_hours' => 96,
        'd2_hours' => 48,
        'ended_relevant_hours' => 72,
    ],
];
