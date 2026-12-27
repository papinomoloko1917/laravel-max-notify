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

    'dahua' => [
        'max_listeners' => (int) env('DAHUA_MANAGER_LIMIT', 4),
        'allowed_networks' => env('DAHUA_ALLOWED_NETWORKS', ''),
        'allowed_ports' => env('DAHUA_ALLOWED_PORTS', '80,443'),
        'denied_networks' => env('DAHUA_DENIED_NETWORKS', ''),
        'block_local_subnets' => env('DAHUA_BLOCK_LOCAL_SUBNETS', false),
        'webhook_base_url' => env('DAHUA_WEBHOOK_BASE_URL', env('APP_URL')),
        'connect_timeout' => env('DAHUA_CONNECT_TIMEOUT', 3),
        'timeout' => env('DAHUA_TIMEOUT', 10),
        'webhook_username_limit_per_minute' => (int) env('DAHUA_WEBHOOK_USERNAME_LIMIT_PER_MINUTE', 60),
        'webhook_ip_limit_per_minute' => (int) env('DAHUA_WEBHOOK_IP_LIMIT_PER_MINUTE', 300),
    ],

    'max' => [
        'base_url' => env('MAX_BASE_URL', 'https://platform-api2.max.ru'),
        'bot_ca_bundle' => resource_path('certificates/max-bot.pem'),
        'token' => env('MAX_TOKEN'),
        'connect_timeout' => env('MAX_CONNECT_TIMEOUT', 3),
        'timeout' => env('MAX_TIMEOUT', 10),
    ],
];
