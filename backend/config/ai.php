<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Active LLM & Embedding Provider
    |--------------------------------------------------------------------------
    */
    'provider' => env('AI_PROVIDER', 'gemini'),

    /*
    |--------------------------------------------------------------------------
    | Google Gemini Settings
    |--------------------------------------------------------------------------
    |
    | 'api_key' is the OrderPilot platform-owned Gemini API key retained for
    | managed voice interactions. Business API / BYOK mode resolves the
    | tenant's encrypted key directly from BusinessAiCredentialResolver.
    |
    */
    'gemini' => [
        'api_key'     => env('GEMINI_API_KEY', env('GEMINI_KEY')),
        'model'       => env('GEMINI_MODEL', 'gemini-3.6-flash'),
        'temperature' => (float) env('GEMINI_TEMPERATURE', 0.2),
        'timeout'     => (int) env('GEMINI_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | AWS Bedrock Settings
    |--------------------------------------------------------------------------
    */
    'bedrock' => [
        'region'                => env('BEDROCK_REGION', env('AWS_DEFAULT_REGION', 'ap-south-1')),
        'managed_model'         => env('BEDROCK_MANAGED_MODEL_ID', 'apac.amazon.nova-lite-v1:0'),
        'temperature'           => (float) env('BEDROCK_TEMPERATURE', 0.2),
        'max_tokens'            => (int) env('BEDROCK_MAX_TOKENS', 2048),
        // Converse attempts per model call, including the first. Only clearly transient
        // failures (throttling, explicitly retryable service errors) are retried, on the
        // same model; the SDK's own retries are off for this client, so this is the total.
        'max_attempts'          => (int) env('BEDROCK_MAX_ATTEMPTS', 3),
        // HTTP limits per Converse call, in seconds. Without them a stuck connection holds a queue
        // worker and the conversation lock until the worker is killed. A timed-out call is not
        // retried (it may already have been processed); the turn fails and the customer gets the fallback.
        'connect_timeout'       => (float) env('BEDROCK_CONNECT_TIMEOUT', 5),
        'timeout'               => (float) env('BEDROCK_TIMEOUT', 60),
        'embedding_model'       => env('BEDROCK_EMBEDDING_MODEL_ID', 'amazon.titan-embed-text-v2:0'),
        'embedding_dimension'   => (int) env('BEDROCK_EMBEDDING_DIMENSION', 1024),
        'embedding_normalize'   => (bool) env('BEDROCK_EMBEDDING_NORMALIZE', true),
        'embedding_concurrency' => (int) env('BEDROCK_EMBEDDING_CONCURRENCY', 5),

        // Applied only when the requested model is an Anthropic Claude model.
        // Adaptive thinking is incompatible with temperature and its tokens count
        // toward max_tokens, so Claude gets its own output budget.
        'anthropic' => [
            'thinking'   => env('BEDROCK_ANTHROPIC_THINKING', 'adaptive'), // adaptive | disabled
            'effort'     => env('BEDROCK_ANTHROPIC_EFFORT', 'low'),        // low | medium | high | xhigh | max
            'max_tokens' => (int) env('BEDROCK_ANTHROPIC_MAX_TOKENS', 8192),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Live-Model Evaluation Harness (php artisan ai:eval)
    |--------------------------------------------------------------------------
    |
    | The harness runs scenarios against an isolated SQLite database and never
    | sends WhatsApp messages. Pricing is optional: models without an entry
    | are reported as unpriced instead of being assigned an assumed rate.
    | Pricing entries: { "<model id>": { "input_per_million": 0.0,
    | "output_per_million": 0.0, "cache_read_per_million": 0.0 } } (USD).
    |
    */
    'evaluation' => [
        'scenario_path' => resource_path('ai-evaluation/scenarios'),
        'output_path'   => storage_path('app/ai-evaluation'),
        'pricing_file'  => env('AI_EVAL_PRICING_FILE'),
        // Evaluation-only grounding judge; never used by the production pipeline.
        'judge_model'   => env('AI_EVAL_JUDGE_MODEL', 'global.anthropic.claude-sonnet-5-5'),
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
