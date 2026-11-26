<?php

return [
    // The smallest manual top-up is a SuperAdmin-controlled, versioned PAYG setting (see PaygPricingSettingsService).
    // Its launch default (PKR 500) lives in config/commercial_billing.php under payg_defaults.

    // The largest single manual top-up, in minor units (PKR 1,000,000.00). A typing slip such as an extra zero is refused with
    // a plain message instead of creating a claim nobody can verify.
    'max_topup_minor' => 100_000_000,

    // Ways a restaurant can pay into the wallet by hand.
    'topup_methods' => ['bank_transfer', 'jazzcash', 'easypaisa'],
];
