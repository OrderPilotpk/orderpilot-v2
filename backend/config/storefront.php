<?php

return [
    'base_domain' => env('STOREFRONT_BASE_DOMAIN', 'orderpilot.pk'),
    'custom_domain_target' => env('STOREFRONT_CUSTOM_DOMAIN_TARGET'),
    'scheme' => env('STOREFRONT_SCHEME', 'https'),
    'provider' => env('STOREFRONT_DOMAIN_PROVIDER', 'configured_target'),
    'cloudfront' => [
        'distribution_id' => env('STOREFRONT_CLOUDFRONT_DISTRIBUTION_ID'),
        'connection_group_id' => env('STOREFRONT_CLOUDFRONT_CONNECTION_GROUP_ID'),
        'region' => env('STOREFRONT_CLOUDFRONT_REGION', 'us-east-1'),
    ],
    'limits' => [
        'max_configured_tables' => 100,
        'max_order_lines' => 50,
        'max_quantity_per_line' => 50,
        'max_add_ons_per_line' => 20,
        'max_public_order_request_bytes' => 65536,
    ],
];
