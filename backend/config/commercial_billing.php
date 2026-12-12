<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default payment terms
    |--------------------------------------------------------------------------
    |
    | Finalized commercial statements are due this many calendar days after
    | their exclusive period end. This is a platform default, not a permanent
    | business-specific policy.
    |
    */
    'payment_terms_days' => (int) env('COMMERCIAL_BILLING_PAYMENT_TERMS_DAYS', 7),

    /*
    | Commercial payment proofs are private evidence only. The configured disk
    | must not be the public disk or declare public visibility.
    */
    'payment_proof_disk' => env('COMMERCIAL_BILLING_PAYMENT_PROOF_DISK'),

    /*
    | Commercial statement PDFs are private tenant documents. The configured disk
    | must not be the public disk or declare public visibility.
    */
    'statement_pdf_disk' => env('COMMERCIAL_BILLING_STATEMENT_PDF_DISK'),

    /*
    | Prepaid wallet billing. OFF until wallet charging on orders is built and verified. While off, no restaurant
    | becomes prepaid (not on approval, not by a SuperAdmin switch), so every restaurant keeps its weekly billing
    | and the wallet stays closed. Restaurants that are already prepaid stay prepaid whatever this says, so turning it
    | off can never bring weekly billing back for a restaurant whose fees the wallet is meant to collect.
    */
    'prepaid_enabled' => (bool) env('COMMERCIAL_PREPAID_BILLING_ENABLED', false),

    /*
    | Paid add-on purchases and renewals (Phase 6). OFF: add-on SKUs, prices, renewal periods and terms await product
    | approval (contract §15.4). While off, no add-on is sold, no wallet is debited for one, and an add-on candidate
    | feature resolves as core, even if an approved catalog version exists. Turning it on needs explicit authorization.
    */
    'addon_purchases_enabled' => (bool) env('COMMERCIAL_ADDON_PURCHASES_ENABLED', false),

    /*
    | Commercial access lifecycle (Phase 7, contract §11 and §11a): healthy / grace / paused for a PAYG restaurant after its
    | free trial, plus SuperAdmin finance incidents for a negative wallet.
    |
    |  mode  off      (default) nothing is recorded and nothing changes: behaviour is exactly that of Phase 6.
    |        observe  durable state, transitions and finance incidents are recorded; no channel is restricted (shadow mode).
    |        enforce  as observe, and the storefront channel policy below applies. Only while grace_hours is configured;
    |                 without it, enforce behaves as observe (policy_configured = false).
    |
    | grace_hours has NO default. 72 hours is the plan's PROPOSAL only (contract §15.3), not an approved policy: it must be
    | set explicitly when product signs it off. Whole hours, 1..720.
    |
    | New paid WhatsApp AI orders never depend on this lifecycle: each one needs its exact commission held in the wallet at
    | creation (WalletOrderLifecycle::reserveForOrder), so grace can never admit an order the wallet cannot cover.
    |
    | Storefront policy per state and public channel: 'open' or 'closed'. PROPOSED defaults (plan §4.2): open during grace,
    | closed once paused. The menu stays readable either way; existing orders, tracking, the dashboard and the KDS are never
    | affected. Only applied in enforce mode.
    */
    'access_lifecycle' => [
        'mode' => env('COMMERCIAL_ACCESS_LIFECYCLE_MODE', 'off'),
        'grace_hours' => env('COMMERCIAL_ACCESS_GRACE_HOURS'),
        // When true, a web / dine-in channel the SuperAdmin does NOT charge is never paused by an empty wallet (owner decision:
        // free channels are never gated). Off by default so the access policy above behaves exactly as it always has.
        'free_channels_stay_open' => (bool) env('COMMERCIAL_ACCESS_FREE_CHANNELS_STAY_OPEN', false),
        'storefront' => [
            'grace' => [
                'table_qr' => env('COMMERCIAL_ACCESS_GRACE_TABLE_QR', 'open'),
                'web' => env('COMMERCIAL_ACCESS_GRACE_WEB', 'open'),
            ],
            'paused' => [
                'table_qr' => env('COMMERCIAL_ACCESS_PAUSED_TABLE_QR', 'closed'),
                'web' => env('COMMERCIAL_ACCESS_PAUSED_WEB', 'closed'),
            ],
        ],
    ],

    /*
    | The built-in prepaid pay-as-you-go terms. They apply only until a SuperAdmin saves a version of the terms
    | (SuperAdmin > Finance > Setup); after that the saved versions rule. All amounts in paisa.
    |
    | Phase 3 commission terms (billing contract D2): 5% of the discounted items subtotal (delivery, taxes and tips are not
    | charged), with NO per-order maximum. They are implemented but NOT ACTIVE until `payg_commission_v2` is switched on:
    | while it is off, the built-in terms stay the original launch terms (3%, at most PKR 75, items + delivery) and a version
    | a SuperAdmin saves keeps the original items + delivery basis. Switching it on never reprices a restaurant that already
    | has a price: only restaurants priced from then on (and global terms a SuperAdmin saves from then on) use the new basis.
    */
    'payg_commission_v2' => (bool) env('COMMERCIAL_PAYG_COMMISSION_V2', false),

    /*
    | Monthly subscription billing: FIVE INDEPENDENT controls, all OFF by default. Phase 1 declared them; Phase 2 reads exactly one
    | (`plan_publication_enabled`: plans can be drafted but not published while it is off). There is no monthly onboarding, payment,
    | transition or notice in this build, so the other four values change nothing today. Later phases
    | each read exactly one control; turning onboarding, plan publication or transitions off must never stop servicing of existing
    | monthly customers (renewal, payment submission and verification, entitlements), which only `servicing_enabled` governs.
    */
    // The version of the pricing-consent text an applicant accepts at sign-up. Bump it when the wording changes.
    'monthly_pricing_terms_version' => (string) env('COMMERCIAL_MONTHLY_PRICING_TERMS_VERSION', 'monthly-pricing-2026-12'),
    // A pricing-text version bump (copy / formatting) does NOT block approval or ask pending customers to re-accept: fresh consent is required
    // for material terms (model, plan version and its price, PAYG commission / fee cap / top-up and the other PAYG terms). Set this to true only
    // when the founder-approved legal wording itself changed materially and every pending customer must accept it again.
    'pricing_text_change_is_material' => (bool) env('COMMERCIAL_PRICING_TEXT_CHANGE_IS_MATERIAL', false),

    'monthly' => [
        'onboarding_enabled' => (bool) env('COMMERCIAL_MONTHLY_ONBOARDING_ENABLED', false),
        'plan_publication_enabled' => (bool) env('COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED', false),
        'transitions_enabled' => (bool) env('COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED', false),
        'servicing_enabled' => (bool) env('COMMERCIAL_MONTHLY_SERVICING_ENABLED', false),
        'notices_mode' => in_array(env('COMMERCIAL_MONTHLY_NOTICES_MODE', 'off'), ['off', 'observe', 'on'], true) ? env('COMMERCIAL_MONTHLY_NOTICES_MODE', 'off') : 'off',
    ],

    /*
    | Monthly subscription e-mail notices (Phase 6). Delivery needs ALL of: notices_mode = on, email_enabled = true, the copy of that
    | notice kind approved (approved_copy: comma separated kinds, or *), and a configured mailer. Every default below keeps delivery OFF.
    | Sender: from_address/from_name/reply_to fall back to the application's mail.from and the support address when empty.
    */
    'notices' => [
        'email_enabled' => (bool) env('COMMERCIAL_MONTHLY_NOTICES_EMAIL_ENABLED', false),
        'approved_copy' => array_values(array_filter(array_map('trim', explode(',', (string) env('COMMERCIAL_MONTHLY_NOTICES_APPROVED_COPY', ''))))),
        'from_address' => env('COMMERCIAL_MONTHLY_NOTICES_FROM_ADDRESS'),
        'from_name' => env('COMMERCIAL_MONTHLY_NOTICES_FROM_NAME', 'OrderPilot Billing'),
        'reply_to' => env('COMMERCIAL_MONTHLY_NOTICES_REPLY_TO'),
        'default_locale' => in_array(env('COMMERCIAL_MONTHLY_NOTICES_DEFAULT_LOCALE', 'en'), ['en', 'ur'], true) ? env('COMMERCIAL_MONTHLY_NOTICES_DEFAULT_LOCALE', 'en') : 'en',
        'max_attempts' => (int) env('COMMERCIAL_MONTHLY_NOTICES_MAX_ATTEMPTS', 5),
        'retry_minutes' => (int) env('COMMERCIAL_MONTHLY_NOTICES_RETRY_MINUTES', 15),
        'batch' => (int) env('COMMERCIAL_MONTHLY_NOTICES_BATCH', 50),
    ],

    /*
    | Billing-model transitions (monthly billing Phase 4). Only read when `monthly.transitions_enabled` is on. An order completed
    | less than this many seconds ago that has no settled fee record yet blocks a switch (the billing job has not processed it).
    */
    'transitions' => [
        'recent_completion_seconds' => (int) env('COMMERCIAL_TRANSITION_RECENT_COMPLETION_SECONDS', 900),
        // How often the executor re-checks a scheduled transition deferred by a temporary blocker (and a blocked one). A scheduled transition
        // that has not executed `subscription.grace_hours` after its effective time is recovered (executed if eligible, else blocked).
        'retry_minutes' => max(1, (int) env('COMMERCIAL_TRANSITION_RETRY_MINUTES', 15)),
    ],

    /*
    | Subscription lifecycle parameters (monthly billing Phase 3). They only matter once a monthly restaurant has a subscription, which
    | needs the rollout controls above; the approved defaults are a three-day grace (A-1) and invoices issued seven days before the end.
    */
    'subscription' => [
        'grace_hours' => (int) env('COMMERCIAL_SUBSCRIPTION_GRACE_HOURS', 72),
        'invoice_lead_days' => (int) env('COMMERCIAL_SUBSCRIPTION_INVOICE_LEAD_DAYS', 7),
        'plan_change_notice_days' => 30,
        // Owner-created plan-change REQUESTS (the old approval path). Plan changes are self-service now (POST billing/subscription/plan-change), so the
        // dashboard no longer creates requests; creation is OFF by default. Existing requests stay listable, withdrawable and resolvable by a SuperAdmin.
        'upgrade_requests_enabled' => (bool) env('COMMERCIAL_UPGRADE_REQUESTS_ENABLED', false),
        // Days before due_at at which a due reminder is raised (A-5: 3 days and 1 day). Used by subscriptions:notify-due.
        'due_reminder_offsets_days' => [3, 1],
    ],

    'payg_defaults' => [
        'commission_basis_points' => 500,
        'max_fee_minor' => null,
        'eligible_value_components' => ['items'],
        'minimum_topup_minor' => (int) env('WALLET_MINIMUM_TOPUP_MINOR', 50000),
    ],

    // The built-in launch terms (in force while payg_commission_v2 is off): 5%, at most PKR 100 per order, items + delivery.
    // Owner decision of 24 Nov 2026 (they were 3% and PKR 75). A version a SuperAdmin saves in Finance > Setup overrides them.
    // Restaurants already priced keep the price they have: only restaurants priced from now on use these.
    'payg_launch_defaults' => [
        'commission_basis_points' => 500,
        'max_fee_minor' => 10000,
        'eligible_value_components' => ['items', 'delivery'],
        'minimum_topup_minor' => (int) env('WALLET_MINIMUM_TOPUP_MINOR', 50000),
    ],
];
