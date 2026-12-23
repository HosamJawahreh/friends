<?php

return [
    'max_concurrent_processes' => max(1, (int) env('MOVIE_IMPORT_CONCURRENCY', 4)),
    'php_binary' => env('MOVIE_IMPORT_PHP_BINARY') ?: PHP_BINARY,
    'setsid_binary' => env('MOVIE_IMPORT_SETSID_BINARY', '/usr/bin/setsid'),
    'qfilm_site_url' => 'https://qfilm.tv',
    'qfilm_site_hosts' => ['qfilm.tv'],
    'cinemeta_poster_hosts' => ['images.metahub.space'],
    'qfilm_download_hosts' => ['liiivideo.com'],
    'qfilm_media_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'QFILM_AUTHORIZED_MEDIA_HOSTS',
            'egy70devssdffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd.visitmycityfor365days.cc',
        )),
    ))),
    'qfilm_media_host_patterns' => [
        '~^egy[0-9]{2}(?:devss|cccddd)?dffdvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd\.visitmycityfor365days\.cc$~D',
    ],
    'timeouts' => [
        'media_inspection_seconds' => max(5, (int) env('MOVIE_MEDIA_INSPECTION_TIMEOUT_SECONDS', 45)),
    ],
];
