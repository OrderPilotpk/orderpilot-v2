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
];
