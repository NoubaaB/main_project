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

    'lmstudio' => [
        'url' => env('LM_STUDIO_URL', 'http://192.168.1.160'),
        'api_url' => env('LM_STUDIO_API_URL', 'http://192.168.1.160:1234/v1'),
        'port' => (int) env('LM_STUDIO_PORT', 1234),
        'api_key' => env('LM_STUDIO_API_KEY', 'lm-studio'),
        'model' => env('LM_STUDIO_MODEL', 'qwen/qwen4-35b-a3b'),
        'timeout' => (int) env('LM_STUDIO_TIMEOUT', 180),
        'connect_timeout' => (int) env('LM_STUDIO_CONNECT_TIMEOUT', 10),
        'lms_path' => env('LM_STUDIO_LMS_PATH', 'lms'),
        'known_models' => [
            'qwen/qwen4-35b-a3b',
            'qwen/qwen3.8-27b',
        ],
    ],

];
