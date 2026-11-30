<?php

return [
    'google' => ['client_id' => env('GOOGLE_CLIENT_ID', '490622533781-kn0ju2q244qbqdjbaeaurh5vrjat8h3r.apps.googleusercontent.com')],
    'stripe' => [
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:4200'),
        'secret' => env('STRIPE_SECRET_KEY'),
        'publishable_key' => env('STRIPE_PUBLISHABLE_KEY'),
        'webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
        'livemode' => (bool) env('STRIPE_LIVEMODE', false),
        'legacy_accounts' => json_decode(env('STRIPE_CONNECTED_ACCOUNTS', '{}'), true) ?? [],
    ],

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

];
