<?php

return [
    'base_domain' => env('STOREFRONT_BASE_DOMAIN', 'orderpilot.pk'),
    'custom_domain_target' => env('STOREFRONT_CUSTOM_DOMAIN_TARGET', 'storefront.orderpilot.pk'),
    'scheme' => env('STOREFRONT_SCHEME', 'https'),
    'limits' => [
        'max_configured_tables' => 100,
        'max_order_lines' => 50,
        'max_quantity_per_line' => 50,
        'max_add_ons_per_line' => 20,
        'max_public_order_request_bytes' => 65536,
    ],
];
