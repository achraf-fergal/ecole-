<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('APP_URL', 'http://localhost:8000').'/api/auth/google/callback'),
    ],
    'assistant' => [
        'provider' => env('ASSISTANT_PROVIDER', 'disabled'),
        'retention_days' => (int) env('ASSISTANT_RETENTION_DAYS', 30),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'fallback_model' => env('GEMINI_FALLBACK_MODEL'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 25),
        'max_output_tokens' => (int) env('GEMINI_MAX_OUTPUT_TOKENS', 700),
        'max_tool_rounds' => (int) env('GEMINI_MAX_TOOL_ROUNDS', 4),
        'max_tool_calls' => (int) env('GEMINI_MAX_TOOL_CALLS', 8),
        'max_execution_seconds' => (int) env('GEMINI_MAX_EXECUTION_SECONDS', 45),
        'quota_enabled' => (bool) env('GEMINI_QUOTA_ENABLED', true),
        'rpm_safety_limit' => (int) env('GEMINI_RPM_SAFETY_LIMIT', 10),
        'tpm_safety_limit' => (int) env('GEMINI_TPM_SAFETY_LIMIT', 30000),
        'max_input_tokens' => (int) env('GEMINI_MAX_INPUT_TOKENS', 12000),
        'daily_internal_budget' => (int) env('GEMINI_DAILY_INTERNAL_BUDGET', 500),
        'quota_timezone' => env('GEMINI_QUOTA_TIMEZONE', 'America/Los_Angeles'),
        'quota_cache_store' => env('GEMINI_QUOTA_CACHE_STORE'),
    ],

    'qdrant' => [
        'url' => env('QDRANT_URL'),
        'api_key' => env('QDRANT_API_KEY'),
        'collection' => env('QDRANT_COLLECTION', 'ecole_public_assistant_knowledge_v1'),
        'timeout' => (int) env('QDRANT_TIMEOUT', 8),
        'vector_size' => (int) env('QDRANT_VECTOR_SIZE', 3072),
    ],

    'assistant_embeddings' => [
        'model' => env('GEMINI_EMBEDDING_MODEL', 'gemini-embedding-2'),
    ],

    'whatsapp' => [
        'app_id' => env('WHATSAPP_APP_ID'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v27.0'),
    ],

    'cloudflare_stream' => [
        'account_id' => env('CLOUDFLARE_STREAM_ACCOUNT_ID'),
        'api_token' => env('CLOUDFLARE_STREAM_API_TOKEN'),
        'customer_code' => env('CLOUDFLARE_STREAM_CUSTOMER_CODE'),

        'allowed_origins' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'CLOUDFLARE_STREAM_ALLOWED_ORIGINS',
                'http://localhost:3000'
            ))
        ))),

        'max_duration_seconds' => (int) env(
            'CLOUDFLARE_STREAM_MAX_DURATION_SECONDS',
            3600
        ),

        'upload_expiry_minutes' => (int) env(
            'CLOUDFLARE_STREAM_UPLOAD_EXPIRY_MINUTES',
            30
        ),

        'max_upload_bytes' => (int) env(
            'CLOUDFLARE_STREAM_MAX_UPLOAD_BYTES',
            5368709120
        ),

        // Cloudflare's default per-video limit is less than 30 GB.
        // Raise this only when the account's higher limit is confirmed.
        'account_max_upload_bytes' => (int) env(
            'CLOUDFLARE_STREAM_ACCOUNT_MAX_UPLOAD_BYTES',
            29999999999
        ),

        'tus_chunk_size_bytes' => (int) env(
            'CLOUDFLARE_STREAM_TUS_CHUNK_SIZE_BYTES',
            52428800
        ),

        'webhook_secret' => env('CLOUDFLARE_STREAM_WEBHOOK_SECRET'),

        'webhook_tolerance_seconds' => (int) env(
            'CLOUDFLARE_STREAM_WEBHOOK_TOLERANCE_SECONDS',
            300
        ),

        'token_ttl_minutes' => (int) env(
            'CLOUDFLARE_STREAM_TOKEN_TTL_MINUTES',
            10
        ),
    ],
];
