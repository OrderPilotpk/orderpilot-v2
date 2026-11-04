<?php

return [
    // Emails about the bot and WhatsApp being broken. On by default only in production, so staging and tests stay quiet.
    'enabled' => filter_var(env('ALERTS_ENABLED', env('APP_ENV') === 'production'), FILTER_VALIDATE_BOOLEAN),

    // Comma separated. Empty: every superadmin account.
    'emails' => env('ALERT_EMAILS', ''),
];
