<?php

return [
    'provider' => 'Aflaam',
    'provider_hosts' => ['aflaam.com'],
    'qfilm_site_url' => 'https://qfilm.tv',
    'qfilm_site_hosts' => ['qfilm.tv'],
    'qfilm_download_hosts' => ['liiivideo.com'],
    'qfilm_media_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'QFILM_AUTHORIZED_MEDIA_HOSTS',
            'egy70devssdffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc',
        )),
    ))),
    'authorized_media_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MOVIE_AUTHORIZED_MEDIA_HOSTS', 'af2.dl365s.com')),
    ))),
    'oracle_worker_token' => env('ORACLE_WORKER_TOKEN'),
    'oracle_task_lease_seconds' => max(120, (int) env('ORACLE_TASK_LEASE_SECONDS', 600)),
    'oracle_worker_session_limit' => max(1, (int) env('ORACLE_WORKER_SESSION_LIMIT', 1)),
    'oracle_import_token' => env('ORACLE_MOVIE_IMPORT_TOKEN'),
    'oracle_import_user_id' => env('ORACLE_MOVIE_IMPORT_USER_ID'),
    'oracle_import_endpoint' => env('ORACLE_MOVIE_IMPORT_ENDPOINT'),
    'search_lock_seconds' => max(
        60,
        (int) env('ORACLE_TASK_LEASE_SECONDS', 600),
    ),
    'timeouts' => [
        'media_inspection_seconds' => max(5, (int) env('MOVIE_MEDIA_INSPECTION_TIMEOUT_SECONDS', 45)),
    ],
];
