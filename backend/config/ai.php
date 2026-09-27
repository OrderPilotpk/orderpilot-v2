<?php

return [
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
        'api_key'     => env('GEMINI_API_KEY', env('GEMINI_KEY')),
        'model'       => env('GEMINI_MODEL', 'gemini-3.6-flash'),
        'temperature' => (float) env('GEMINI_TEMPERATURE', 0.2),
        'timeout'     => (int) env('GEMINI_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Conversation Session Inactivity Timeout
    |--------------------------------------------------------------------------
    |
    | Default idle hours before an inbound customer message triggers a new
    | conversation session, expiring stale carts and ephemeral clarification state.
    |
    */
    'conversation_idle_hours' => (int) env('AI_CONVERSATION_IDLE_HOURS', 24),

    /*
    |--------------------------------------------------------------------------
    | Explicit Test Semantic Fallback (Testing Only)
    |--------------------------------------------------------------------------
    |
    | When running under PHPUnit, allows explicit test-only deterministic vectors.
    | Always disabled by default in production.
    |
    */
    'test_semantic_fallback' => (bool) env('AI_TEST_SEMANTIC_FALLBACK', false),
];
