<?php

return [
    'providers' => array_filter(array_map('trim', explode(',', env('MOVIE_SOURCE_PROVIDERS', 'FaselHD,EgyDead,Internet Archive')))),
    'node' => env('MOVIE_SOURCE_NODE', 'node'),
    'cdp_url' => env('MOVIE_SOURCE_CDP_URL'),
    'fasel_origin' => env('MOVIE_SOURCE_FASEL_ORIGIN', 'https://web122218x.faselhdx.life'),
    'use_default_cdp_context' => env('MOVIE_SOURCE_USE_DEFAULT_CONTEXT', true),
    'chrome' => env('MOVIE_SOURCE_CHROME'),
    'ld_library_path' => env('MOVIE_SOURCE_LD_LIBRARY_PATH'),
    'catalog_enabled' => env('MOVIE_CATALOG_ENABLED', true),
    'search_lock_seconds' => max(
        60,
        (int) env('MOVIE_SOURCE_SEARCH_LOCK_SECONDS', 360),
        (int) env('MOVIE_SOURCE_OVERALL_TIMEOUT_SECONDS', 150)
            + (int) env('INTERNET_ARCHIVE_SEARCH_BUDGET_SECONDS', 75)
            + 60,
    ),
    'browser_sessions' => [
        'limit' => max(1, (int) env('MOVIE_SOURCE_SESSION_LIMIT', 1)),
        'queue_timeout_seconds' => max(0, (int) env('MOVIE_SOURCE_SESSION_QUEUE_TIMEOUT_SECONDS', 0)),
        'lock_seconds' => max(60, (int) env('MOVIE_SOURCE_SESSION_LOCK_SECONDS', 240)),
    ],
    'timeouts' => [
        'cdp_connect_ms' => max(1000, (int) env('MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS', 10000)),
        'context_creation_ms' => max(1000, (int) env('MOVIE_SOURCE_CONTEXT_TIMEOUT_MS', 10000)),
        'page_navigation_ms' => max(1000, (int) env('MOVIE_SOURCE_NAVIGATION_TIMEOUT_MS', 12000)),
        'challenge_wait_ms' => max(1000, (int) env('MOVIE_SOURCE_CHALLENGE_WAIT_MS', 20000)),
        'provider_search_ms' => max(1000, (int) env('MOVIE_SOURCE_PROVIDER_TIMEOUT_MS', 45000)),
        'http_request_ms' => max(1000, (int) env('MOVIE_SOURCE_HTTP_TIMEOUT_MS', 12000)),
        'metadata_ms' => max(1000, (int) env('MOVIE_SOURCE_METADATA_TIMEOUT_MS', 15000)),
        'overall_search_seconds' => max(30, (int) env('MOVIE_SOURCE_OVERALL_TIMEOUT_SECONDS', 150)),
        'resolve_seconds' => max(30, (int) env('MOVIE_SOURCE_RESOLVE_TIMEOUT_SECONDS', 120)),
        'media_inspection_seconds' => max(5, (int) env('MOVIE_MEDIA_INSPECTION_TIMEOUT_SECONDS', 45)),
    ],
    'archive' => [
        'connect_timeout_seconds' => max(3, (int) env('INTERNET_ARCHIVE_CONNECT_TIMEOUT_SECONDS', 10)),
        'search_timeout_seconds' => max(5, (int) env('INTERNET_ARCHIVE_SEARCH_TIMEOUT_SECONDS', 30)),
        'metadata_timeout_seconds' => max(5, (int) env('INTERNET_ARCHIVE_METADATA_TIMEOUT_SECONDS', 25)),
        'file_timeout_seconds' => max(5, (int) env('INTERNET_ARCHIVE_FILE_TIMEOUT_SECONDS', 15)),
        'poster_timeout_seconds' => max(5, (int) env('INTERNET_ARCHIVE_POSTER_TIMEOUT_SECONDS', 12)),
        'retry_attempts' => max(1, min(4, (int) env('INTERNET_ARCHIVE_RETRY_ATTEMPTS', 3))),
        'search_budget_seconds' => max(15, (int) env('INTERNET_ARCHIVE_SEARCH_BUDGET_SECONDS', 75)),
    ],
];
