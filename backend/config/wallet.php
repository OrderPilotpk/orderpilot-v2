<?php

return [
    // Smallest manual top-up a restaurant may submit, in minor units (paisa). PKR 500 at launch. Read through
    // WalletTopUpPolicy, which is the single place to switch to a versioned, effective-dated SuperAdmin setting.
    'minimum_topup_minor' => (int) env('WALLET_MINIMUM_TOPUP_MINOR', 50000),

    // Ways a restaurant can pay into the wallet by hand.
    'topup_methods' => ['bank_transfer', 'jazzcash', 'easypaisa'],
];
