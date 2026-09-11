<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'whatsapp_gateway' => [
        'url' => env('BAILEYS_GATEWAY_URL', 'http://localhost:3001'),
        'secret' => env('GATEWAY_SECRET', 'orderpilot_gateway_secret_key_12345'),
    ],

    'n8n' => [
        'chatbot_url' => env('N8N_CHATBOT_URL', 'https://ebadkhan.app.n8n.cloud/webhook/orderpilot-chat'),
        'chatbot_timeout' => (int) env('N8N_CHATBOT_TIMEOUT', 20),
        'webhook_secret' => env('N8N_WEBHOOK_SECRET'),
        'api_key' => env('N8N_API_KEY'),
    ],
];
