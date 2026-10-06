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
        'embedding_model'       => env('BEDROCK_EMBEDDING_MODEL_ID', 'amazon.titan-embed-text-v2:0'),
        'embedding_dimension'   => (int) env('BEDROCK_EMBEDDING_DIMENSION', 1024),
        'embedding_normalize'   => (bool) env('BEDROCK_EMBEDDING_NORMALIZE', true),
        'embedding_concurrency' => (int) env('BEDROCK_EMBEDDING_CONCURRENCY', 5),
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

    /*
    |--------------------------------------------------------------------------
    | Managed AWS Speech-to-Text (SageMaker ASR)
    |--------------------------------------------------------------------------
    */
    'speech' => [
        'sagemaker' => [
            'provider' => env('AI_MANAGED_SPEECH_PROVIDER', 'sagemaker'),
            'endpoint' => env('AI_MANAGED_SPEECH_ENDPOINT', 'orderpilot-voice-asr-staging'),
            'model'    => env('AI_MANAGED_SPEECH_MODEL', 'omniASR_CTC_300M_v2'),
            'region'   => env('AI_MANAGED_SPEECH_REGION', env('AWS_DEFAULT_REGION', 'ap-south-1')),
        ],
    ],
];
