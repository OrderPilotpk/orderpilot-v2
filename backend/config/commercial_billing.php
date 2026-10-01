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
];
