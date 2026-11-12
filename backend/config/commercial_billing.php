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

    'payg_defaults' => [
        'commission_basis_points' => 500,
        'max_fee_minor' => null,
        'eligible_value_components' => ['items'],
        'minimum_topup_minor' => (int) env('WALLET_MINIMUM_TOPUP_MINOR', 50000),
    ],

    // The original launch terms (in force while payg_commission_v2 is off). Prices built from them are kept forever.
    'payg_launch_defaults' => [
        'commission_basis_points' => 300,
        'max_fee_minor' => 7500,
        'eligible_value_components' => ['items', 'delivery'],
        'minimum_topup_minor' => (int) env('WALLET_MINIMUM_TOPUP_MINOR', 50000),
    ],
];
