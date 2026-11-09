<?php

return [
    // The smallest manual top-up is a SuperAdmin-controlled, versioned PAYG setting (see PaygPricingSettingsService).
    // Its launch default (PKR 500) lives in config/commercial_billing.php under payg_defaults.

    // Ways a restaurant can pay into the wallet by hand.
    'topup_methods' => ['bank_transfer', 'jazzcash', 'easypaisa'],
];
