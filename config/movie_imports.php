<?php

return [
    'providers' => array_filter(array_map('trim', explode(',', env('MOVIE_SOURCE_PROVIDERS', 'FaselHD,EgyDead,Internet Archive')))),
    'node' => env('MOVIE_SOURCE_NODE', 'node'),
    'cdp_url' => env('MOVIE_SOURCE_CDP_URL'),
    'chrome' => env('MOVIE_SOURCE_CHROME'),
    'ld_library_path' => env('MOVIE_SOURCE_LD_LIBRARY_PATH'),
    'catalog_enabled' => env('MOVIE_CATALOG_ENABLED', true),
];
