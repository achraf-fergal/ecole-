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
        // Let an enabled Gemini provider answer purely general questions
        // (translation, grammar, study tips) that no verified center
        // information covers. Center-specific facts always stay grounded
        // or abstained. Only effective when provider=gemini.
        'general_answers' => filter_var(env('ASSISTANT_GENERAL_ANSWERS', true), FILTER_VALIDATE_BOOLEAN),
        // Bounded tool-calling agent (next phase). Hard-disabled by
        // default: enabling it requires the quota manager budgets below
        // to be set deliberately for the deployment's provider tier.
        'agent_enabled' => filter_var(env('ASSISTANT_AGENT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'agent' => [
            'max_rounds' => (int) env('ASSISTANT_AGENT_MAX_ROUNDS', 3),
            'max_tool_calls_per_turn' => (int) env('ASSISTANT_AGENT_MAX_TOOL_CALLS', 6),
            'model' => env('ASSISTANT_AGENT_MODEL', 'gemini-3.5-flash-lite'),
        ],
        // Provider usage budgets enforced by AssistantQuotaManager.
        // A limit of 0 means unlimited. Defaults assume the Gemini
        // free tier (project-wide, resets midnight Pacific) and leave
        // headroom because several model variants share the project.
        'quota' => [
            'timezone' => env('ASSISTANT_QUOTA_RESET_TIMEZONE', 'America/Los_Angeles'),
            'agent_calls_per_minute' => (int) env('ASSISTANT_QUOTA_AGENT_PER_MINUTE', 12),
            'agent_calls_per_day' => (int) env('ASSISTANT_QUOTA_AGENT_PER_DAY', 150),
            'agent_calls_per_center_per_day' => (int) env('ASSISTANT_QUOTA_PER_CENTER_AGENT_PER_DAY', 0),
            'generations_per_minute' => (int) env('ASSISTANT_QUOTA_GENERATION_PER_MINUTE', 30),
            'generations_per_day' => (int) env('ASSISTANT_QUOTA_GENERATION_PER_DAY', 400),
            'generations_per_center_per_day' => (int) env('ASSISTANT_QUOTA_PER_CENTER_GENERATION_PER_DAY', 0),
            'embeddings_per_minute' => (int) env('ASSISTANT_QUOTA_EMBEDDING_PER_MINUTE', 80),
            'embeddings_per_day' => (int) env('ASSISTANT_QUOTA_EMBEDDING_PER_DAY', 800),
        ],
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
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
