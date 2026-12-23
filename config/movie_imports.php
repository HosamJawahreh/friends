<?php

return [
    'providers' => ['Aflaam', 'MyCima', 'TopCinema'],
    'provider_hosts' => [
        'Aflaam' => ['aflaam.com'],
        'MyCima' => ['mycima.fly'],
        'TopCinema' => ['web6.topcinema.fan', 'topcineema.com', 'web.topcineema.com', 'topcineema.guru'],
    ],
    'download_server_hosts' => [
        'down.vidtube.one', 'updown.cam', 'bowfile.com', 'down.mdiaload.com',
        'nitroflare.com', '1fichier.com', '1cloudfile.com', 'ddownload.com',
    ],
    'authorized_media_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MOVIE_AUTHORIZED_MEDIA_HOSTS', 'cdn-video.xyz,azrak.cddn.space,af2.dl365s.com')),
    ))),
    'node' => env('MOVIE_SOURCE_NODE', 'node'),
    'cdp_url' => env('MOVIE_SOURCE_CDP_URL'),
    'use_default_cdp_context' => env('MOVIE_SOURCE_USE_DEFAULT_CONTEXT', false),
    'oracle_import_token' => env('ORACLE_MOVIE_IMPORT_TOKEN'),
    'oracle_import_user_id' => env('ORACLE_MOVIE_IMPORT_USER_ID'),
    'oracle_import_endpoint' => env('ORACLE_MOVIE_IMPORT_ENDPOINT'),
    'chrome' => env('MOVIE_SOURCE_CHROME'),
    'ld_library_path' => env('MOVIE_SOURCE_LD_LIBRARY_PATH'),
    'search_lock_seconds' => max(
        60,
        (int) env('MOVIE_SOURCE_SEARCH_LOCK_SECONDS', 360),
        (int) env('MOVIE_SOURCE_OVERALL_TIMEOUT_SECONDS', 150) + 30,
    ),
    'browser_sessions' => [
        'limit' => max(1, (int) env('MOVIE_SOURCE_SESSION_LIMIT', 1)),
        'queue_timeout_seconds' => max(0, (int) env('MOVIE_SOURCE_SESSION_QUEUE_TIMEOUT_SECONDS', 0)),
        'lock_seconds' => max(60, (int) env('MOVIE_SOURCE_SESSION_LOCK_SECONDS', 240)),
    ],
    'timeouts' => [
        'cdp_connect_ms' => max(30000, (int) env('MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS', 30000)),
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
];
