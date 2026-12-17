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

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'unsloth' => [
        'url' => env('UNSLOTH_STUDIO_URL', 'http://192.168.1.160:8888'),
        'api_url' => env('UNSLOTH_STUDIO_API_URL', 'http://192.168.1.160:8888/v1'),
        'port' => (int) env('UNSLOTH_STUDIO_PORT', 8888),
        'api_key' => env('UNSLOTH_STUDIO_API_KEY', ''),
        'model' => env('UNSLOTH_STUDIO_MODEL', 'lmstudio-community/Qwen3.8-27B-GGUF'),
        'timeout' => (int) env('UNSLOTH_STUDIO_TIMEOUT', 180),
        'connect_timeout' => (int) env('UNSLOTH_STUDIO_CONNECT_TIMEOUT', 10),
        'allow_external_provider' => (bool) env('UNSLOTH_ALLOW_EXTERNAL_PROVIDER', false),
        'known_models' => [
            'lmstudio-community/Qwen3.8-27B-GGUF',
            'lmstudio-community/Qwen4-35B-A3B-GGUF',
        ],
    ],

];
