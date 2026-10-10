<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Subscription Billing Policy Version
    |--------------------------------------------------------------------------
    |
    | 'v1_prorated_signup_anchor' - Historical initial proration anchored to signup date.
    | 'v2_full_month_trial_anchor' - 14-day trial followed by full calendar month at published plan price.
    |
    | Kept disabled (v1) by default until full late-payment and migration safeguards are approved.
    |
    */
    'policy_version' => env('SUBSCRIPTION_BILLING_POLICY_VERSION', 'v1_prorated_signup_anchor'),

    /*
    |--------------------------------------------------------------------------
    | Storage disk for payment proofs
    |--------------------------------------------------------------------------
    */
    'payment_proof_disk' => env('SUBSCRIPTION_BILLING_PAYMENT_PROOF_DISK'),
];
