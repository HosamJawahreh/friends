<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FilmohubPosterDownloader
{
    private const MAX_IMAGE_BYTES = 8_000_000;

    public function __construct(private PosterArtworkGenerator $artwork) {}

    public function download(string $url): string
    {
        if (! $this->isApprovedUrl($url)) {
            throw new RuntimeException('The Filmohub poster URL is invalid.');
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout(20)
                ->withoutRedirecting()
                ->get($url);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Filmohub poster could not be reached.', 0, $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Filmohub poster could not be downloaded.');
        }

        $contents = $response->body();
        if (strlen($contents) > self::MAX_IMAGE_BYTES) {
            throw new RuntimeException('The Filmohub poster exceeds the supported image size.');
        }

        return $this->artwork->convertToPortraitWebp($contents)['contents'];
    }

    private function isApprovedUrl(string $url): bool
    {
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'www.filmohub.com'
            && ($parts['path'] ?? null) === '/api/img'
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['port']);
    }
}
