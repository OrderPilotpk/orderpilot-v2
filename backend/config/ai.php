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
        // Prompt caching for Claude models on Converse. Off by default. When on, cache checkpoints are added after
        // the tool definitions, after the system prompt and after the last message, so the part of the prompt
        // that repeats on every call (and, in a longer chat, the earlier turns) is billed at the cache-read
        // rate. Claude only; other model families never get cache points. Entries live for about 5 minutes.
        'prompt_caching'        => (bool) env('AI_BEDROCK_PROMPT_CACHING', false),

        // Dollar cost of Converse calls. Off by default: a call then stays 'unresolved', as before. When on,
        // every finalized call is priced from the table below and flows into the existing PKR/fee pipeline.
        // Rates are USD per million tokens, copied from the AWS Bedrock price list; a model that is not in the
        // table stays unresolved with a clear message, never a guessed price. Keys are exact model or
        // inference-profile ids.
        'pricing_enabled'       => (bool) env('AI_BEDROCK_PRICING_ENABLED', false),
        'pricing' => [
            'version' => 'aws-bedrock-price-list-2026-10-30',
            // Prompts above this many tokens use the model's 'long_context' rates when it has them.
            'long_context_threshold' => 100000,
            'rates' => [
                'global.anthropic.claude-sonnet-5-5' => [
                    'input' => '2.00', 'output' => '10.00', 'cache_read' => '0.10', 'cache_write' => '2.50',
                ],
                'global.anthropic.claude-haiku-5-5' => [
                    'input' => '0.10', 'output' => '0.50', 'cache_read' => '0.01', 'cache_write' => '0.125',
                    'long_context' => ['input' => '0.50', 'output' => '2.50', 'cache_read' => '0.05', 'cache_write' => '0.625'],
                ],
                // Regional (ap-south-1) prices for the legacy bot's default model.
                'apac.amazon.nova-lite-v1:0' => [
                    'input' => '0.071', 'output' => '0.284', 'cache_read' => '0.071', 'cache_write' => '0.071',
                ],
                'apac.amazon.nova-micro-v1:0' => [
                    'input' => '0.041', 'output' => '0.164', 'cache_read' => '0.041', 'cache_write' => '0.041',
                ],
            ],
        ],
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
    | Menu import from image (plan feature menu_image_import)
    |--------------------------------------------------------------------------
    |
    | The owner uploads photos of a menu; one Bedrock call reads them all and
    | streams one item per line. Nothing is written to the menu until the owner
    | reviews the result. `enabled` is the kill switch (no new imports at all).
    | Extraction needs no reasoning, so thinking is off for this call and every
    | output token is an item.
    |
    */
    'menu_image_import' => [
        'enabled'              => (bool) env('MENU_IMAGE_IMPORT_ENABLED', true),
        'model'                => env('MENU_IMAGE_IMPORT_MODEL', 'global.anthropic.claude-haiku-5-5'),
        'max_output_tokens'    => (int) env('MENU_IMAGE_IMPORT_MAX_OUTPUT_TOKENS', 12000),
        'daily_limit'          => (int) env('MENU_IMAGE_IMPORT_DAILY_LIMIT', 10),
        'max_images'           => 5,
        'max_image_kb'         => 8192,
        // Longest side and total pixels of one picture, read from its header before anything decodes it.
        'max_side_px'          => 8000,
        'max_megapixels'       => 40,
        'max_items'            => 300,
        'max_variants'         => 12,
        // A run still queued or reading after this many minutes is marked failed (timeout).
        'stale_after_minutes'  => (int) env('MENU_IMAGE_IMPORT_STALE_MINUTES', 10),
        // The same pictures again within this window return the earlier result without a new AI call.
        'dedupe_hours'         => 24,
        // Uploaded pictures are deleted when the run ends; anything left behind (a killed worker) is purged after this.
        'retention_hours'      => 24,
        // DB writes of streamed items are throttled to about one per this many milliseconds.
        'write_interval_ms'    => 750,
        // HTTP limit for the one Bedrock call, in seconds. Kept below the job timeout (170 s), which is below the queue's retry_after.
        'timeout'              => (float) env('MENU_IMAGE_IMPORT_TIMEOUT', 150),
        // Phase 2, in the same job: text-only calls that suggest the "details for the assistant" (aliases, ingredients, spice...).
        // A failure never fails the import; it finishes with a notice. It is not counted against the daily limit.
        'enrich' => [
            'enabled'           => (bool) env('MENU_IMAGE_IMPORT_ENRICH_ENABLED', true),
            'batch_size'        => 40,
            // Output cap per item of a batch (about 80-110 tokens are used) plus a fixed margin, never above max_output_tokens.
            'tokens_per_item'   => 150,
            'max_output_tokens' => 6500,
            // Seconds from the job's start after which no new batch begins (the job stops at 170 s), and the least time a batch needs.
            'budget_seconds'    => 150,
            'min_batch_seconds' => 20,
            // HTTP limit for one enrichment call, in seconds (lowered to the time left in the budget).
            'timeout'           => 60,
        ],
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
