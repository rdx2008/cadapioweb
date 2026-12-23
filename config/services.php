<?php

return [

    'saas_asaas' => [
        'environment' => env('SAAS_ASAAS_ENVIRONMENT', 'sandbox'),
        'key' => env('SAAS_ASAAS_API_KEY'),
        'webhook_token' => env('SAAS_ASAAS_WEBHOOK_TOKEN'),
    ],
    'delivery_map' => ['tiles' => env('DELIVERY_MAP_TILES_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png')],
    'geoapify' => [
        'key' => env('GEOAPIFY_API_KEY'),
        'daily_limit' => (int) env('GEOCODING_DAILY_LIMIT', 2800),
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
