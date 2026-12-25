<?php

return [
    'max_concurrent_processes' => max(1, (int) env('MOVIE_IMPORT_CONCURRENCY', 4)),
    'php_binary' => env('MOVIE_IMPORT_PHP_BINARY') ?: PHP_BINARY,
    'setsid_binary' => env('MOVIE_IMPORT_SETSID_BINARY', '/usr/bin/setsid'),
    'providers' => [
        'qfilm_enabled' => (bool) env('MOVIE_SOURCE_QFILM_ENABLED', true),
        'akwam_enabled' => (bool) env('MOVIE_SOURCE_AKWAM_ENABLED', true),
        'filmohub_enabled' => (bool) env('MOVIE_SOURCE_FILMOHUB_ENABLED', true),
    ],
    'qfilm_site_url' => 'https://qfilm.tv',
    'qfilm_site_hosts' => ['qfilm.tv'],
    'filmohub_site_hosts' => ['www.filmohub.com'],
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
        '~^eg(?:y|yy)[0-9]{2}(?:devssdff|cccddddff|ccddddff|ddddff|dff)dvwerwe432vxcvxcvbcx321scvxv45cdsw1dfdsfsd\.visitmycityfor365days\.cc$~D',
    ],
    'akwam_site_url' => 'https://as.akwam.tube',
    'akwam_site_hosts' => ['as.akwam.tube'],
    'akwam_albaplayer_hosts' => ['w.aflamy.pro'],
    'akwam_player_hosts' => ['mp4plus.cyou'],
    'akwam_media_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'AKWAM_AUTHORIZED_MEDIA_HOSTS',
            'aflm-srv1-lkf.cdnz.quest,aflam-store1-lfd.cdnz.quest',
        )),
    ))),
    'akwam_media_host_patterns' => [
        '~^aflm-[a-z0-9-]+\.cdnz\.quest$~D',
    ],
    'filmohub_media_hosts' => [
        's1.dlofwar.top',
        's3.dlofwar.top',
        's10.dlofwar.top',
        's4.avadl.top',
        's8.avadl.top',
    ],
    'timeouts' => [
        'media_inspection_seconds' => max(5, (int) env('MOVIE_MEDIA_INSPECTION_TIMEOUT_SECONDS', 45)),
    ],
];
