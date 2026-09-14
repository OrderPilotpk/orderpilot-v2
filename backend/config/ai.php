<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default AI Chatbot Engine
    |--------------------------------------------------------------------------
    |
    | Supported: "native", "n8n"
    |
    */
    'engine' => env('AI_CHATBOT_ENGINE', 'native'),

    /*
    |--------------------------------------------------------------------------
    | Active LLM Provider
    |--------------------------------------------------------------------------
    |
    | Phase 1 supports "gemini" only.
    |
    */
    'provider' => env('AI_PROVIDER', 'gemini'),

    /*
    |--------------------------------------------------------------------------
    | Google Gemini Settings
    |--------------------------------------------------------------------------
    */
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', env('GEMINI_KEY')),
        'model' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
        'temperature' => (float) env('GEMINI_TEMPERATURE', 0.2),
        'timeout' => (int) env('GEMINI_TIMEOUT', 30),
    ],
];
