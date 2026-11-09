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
    | The approved launch terms for prepaid pay-as-you-go. They apply only until a SuperAdmin saves a version of the terms
    | (SuperAdmin > Finance > Setup); after that the saved versions rule. 3% commission, at most PKR 75 per order, and PKR 500
    | as the smallest wallet top-up (all in paisa).
    */
    'payg_defaults' => [
        'commission_basis_points' => 300,
        'max_fee_minor' => 7500,
        'minimum_topup_minor' => (int) env('WALLET_MINIMUM_TOPUP_MINOR', 50000),
    ],
];
