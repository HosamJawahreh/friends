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

    'subdl' => [
        'api_key' => env('SUBDL_API_KEY'),
    ],

    'subsource' => [
        'api_key' => env('SUBSOURCE_API_KEY'),
        'base_url' => env('SUBSOURCE_API_BASE_URL', 'https://api.subsource.net/api/v1'),
    ],

    'subtitle_search' => [
        'max_concurrency' => env('SUBTITLE_SEARCH_MAX_CONCURRENCY', 3),
        'timeout_seconds' => env('SUBTITLE_SEARCH_TIMEOUT_SECONDS', 5),
        'global_timeout_seconds' => env('SUBTITLE_SEARCH_GLOBAL_TIMEOUT_SECONDS', 10),
        'result_cache_minutes' => env('SUBTITLE_SEARCH_RESULT_CACHE_MINUTES', 10),
        'providers' => [
            'subsource' => [
                'enabled' => env('SUBSOURCE_SEARCH_ENABLED', true),
                'minimum_interval_ms' => env('SUBSOURCE_SEARCH_MIN_INTERVAL_MS', 1000),
            ],
            'subdl' => [
                'enabled' => env('SUBDL_SEARCH_ENABLED', true),
                'minimum_interval_ms' => env('SUBDL_SEARCH_MIN_INTERVAL_MS', 1000),
            ],
            'subtitlecat' => [
                'enabled' => env('SUBTITLECAT_SEARCH_ENABLED', false),
                'minimum_interval_ms' => env('SUBTITLECAT_SEARCH_MIN_INTERVAL_MS', 1000),
            ],
        ],
    ],

    'ffmpeg_binary' => env('FFMPEG_BINARY'),
    'ffprobe_binary' => env('FFPROBE_BINARY'),
    'ffmpeg_ca_file' => env('FFMPEG_CA_FILE'),

];
