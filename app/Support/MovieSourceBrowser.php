<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use RuntimeException;

class MovieSourceBrowser
{
    /** @return array<string, mixed> */
    public function run(string $action, string $value, ?string $site = null): array
    {
        $command = ['node', base_path('scripts/movie-source.mjs'), $action, $value];

        if ($site !== null) {
            $command[] = $site;
        }

        $result = Process::env([
            'MOVIE_SOURCE_CDP_URL' => (string) config('movie_imports.cdp_url'),
            'MOVIE_SOURCE_CHROME' => (string) config('movie_imports.chrome'),
        ])->timeout(120)->run($command);

        if ($result->failed()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'Movie source browser failed. Check Chrome and the site connection.');
        }

        $data = json_decode($result->output(), true);

        if (! is_array($data)) {
            throw new RuntimeException('Movie source browser returned an invalid response.');
        }

        return $data;
    }
}
