<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class InternetArchiveMovieProvider
{
    private const MIN_DURATION = 3600;

    private const REJECT = '/\b(trailer|teaser|featurette|interview|review|clip|clips|poster|image|promo|promotional|footage|test|behind the scenes|making of|analysis|reaction|scene|opening|logo)\b/i';

    /** @return array<int, array{site: string, title: string, url: string, poster: string}> */
    public function search(string $title): array
    {
        $terms = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $title);
        $terms = trim(preg_replace('/\s+/u', ' ', $terms));
        if ($terms === '') {
            return [];
        }

        $response = Http::connectTimeout(5)->timeout(15)->get('https://archive.org/advancedsearch.php', [
            'q' => 'mediatype:movies AND title:('.implode(' AND ', array_map(fn (string $term): string => '"'.$term.'"', explode(' ', $terms))).')',
            'fl' => ['identifier', 'title', 'year', 'date', 'mediatype'],
            'rows' => 30,
            'output' => 'json',
        ]);
        if (! $response->successful()) {
            throw new RuntimeException(in_array($response->status(), [403, 429], true)
                ? 'ACCESS_BLOCKED: Internet Archive API returned HTTP '.$response->status().'.'
                : 'Internet Archive API returned HTTP '.$response->status().'.');
        }

        $requestedYear = preg_match('/\b(19|20)\d{2}\b/', $terms, $yearMatch) ? $yearMatch[0] : null;
        $baseTitle = trim(preg_replace('/\b(19|20)\d{2}\b/', '', $terms));
        $normalizedSearch = $this->normalize($baseTitle);
        $candidates = collect($response->json('response.docs', []))->filter(function ($item) use ($normalizedSearch, $requestedYear): bool {
            return is_array($item) && ($item['mediatype'] ?? null) === 'movies'
                && ! preg_match(self::REJECT, (string) ($item['title'] ?? ''))
                && $this->titleMatches((string) ($item['title'] ?? ''), $normalizedSearch, $requestedYear !== null);
        })->sortByDesc(function ($item) use ($normalizedSearch, $requestedYear): int {
            $exact = $this->normalize((string) ($item['title'] ?? '')) === $normalizedSearch ? 2 : 0;
            $year = $requestedYear !== null && $this->itemYear($item) === $requestedYear ? 1 : 0;

            return $exact + $year;
        })->take(8);

        $results = [];
        foreach ($candidates as $item) {
            $id = $item['identifier'] ?? null;
            $name = $item['title'] ?? null;
            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9._-]+$/', $id) || ! is_string($name)) {
                continue;
            }
            $metadata = $this->metadata($id);
            $files = $this->playableFiles($metadata['files'] ?? []);
            if (($metadata['metadata']['mediatype'] ?? null) !== 'movies'
                || ! $this->titleMatches((string) ($metadata['metadata']['title'] ?? ''), $normalizedSearch, $requestedYear !== null)
                || preg_match(self::REJECT, (string) ($metadata['metadata']['title'] ?? ''))
                || ($requestedYear !== null && $this->itemYear($metadata['metadata']) !== $requestedYear)
                || $files === []
                || ! $this->isReachable($id, $files[0]['name'])) {
                continue;
            }
            $results[] = [
                'site' => 'Internet Archive', 'title' => $name,
                'url' => 'https://archive.org/details/'.$id,
                'poster' => 'https://archive.org/services/img/'.$id,
            ];
        }

        return $results;
    }

    /** @return array{site: string, variants: array<int, array{quality: int, url: string, duration: float}>} */
    public function resolve(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (parse_url($url, PHP_URL_HOST) !== 'archive.org' || ! preg_match('~^/details/([A-Za-z0-9._-]+)$~', $path ?: '', $match)) {
            throw new RuntimeException('Invalid Internet Archive movie URL.');
        }

        $metadata = $this->metadata($match[1]);
        if (($metadata['metadata']['mediatype'] ?? null) !== 'movies'
            || preg_match(self::REJECT, (string) ($metadata['metadata']['title'] ?? ''))) {
            throw new RuntimeException('The Archive item is not a feature film.');
        }
        $files = collect($this->playableFiles($metadata['files'] ?? []))
            ->sortBy(fn ($file): int => abs((int) ($file['height'] ?? 720) - 720))
            ->values();

        return [
            'site' => 'Internet Archive',
            'variants' => $files->map(fn ($file): array => [
                'quality' => (int) ($file['height'] ?? 0),
                'url' => 'https://archive.org/download/'.$match[1].'/'.rawurlencode($file['name']),
                'duration' => $this->duration($file['length'] ?? null),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function metadata(string $id): array
    {
        $response = Http::connectTimeout(3)->timeout(7)->get('https://archive.org/metadata/'.$id);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Internet Archive metadata is unavailable.');
        }

        return $response->json();
    }

    private function isReachable(string $id, string $filename): bool
    {
        try {
            $response = Http::connectTimeout(3)->timeout(6)
                ->head('https://archive.org/download/'.$id.'/'.rawurlencode($filename));
            $contentType = mb_strtolower($response->header('Content-Type', ''));

            return $response->successful()
                && (str_contains($contentType, 'video/') || str_contains($contentType, 'application/octet-stream'));
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<int, mixed> $files
     * @return array<int, array<string, mixed>>
     */
    private function playableFiles(array $files): array
    {
        return array_values(array_filter($files, fn ($file): bool => is_array($file)
            && is_string($file['name'] ?? null)
            && preg_match('/\.mp4$/i', $file['name'])
            && ! preg_match(self::REJECT, $file['name'])
            && (int) ($file['size'] ?? 0) > 10_000_000
            && (int) ($file['size'] ?? 0) < 2_000_000_000
            && $this->duration($file['length'] ?? null) >= self::MIN_DURATION));
    }

    private function duration(mixed $length): float
    {
        if (is_numeric($length)) {
            return (float) $length;
        }
        if (is_string($length) && preg_match('/^(\d+):(\d{2}):(\d{2})(?:\.\d+)?$/', $length, $parts)) {
            return (float) ($parts[1] * 3600 + $parts[2] * 60 + $parts[3]);
        }

        return 0;
    }

    private function normalize(string $title): string
    {
        $title = preg_replace('/\b(19|20)\d{2}\b/', '', mb_strtolower($title));

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title));
    }

    private function titleMatches(string $title, string $search, bool $exact): bool
    {
        $normalized = $this->normalize($title);

        return $search !== '' && ($normalized === $search || (! $exact && (bool) preg_match('/^'.preg_quote($search, '/').' (?:[2-9]|ii|iii|iv|v)(?: |$)/u', $normalized)));
    }

    /** @param array<string, mixed> $item */
    private function itemYear(array $item): ?string
    {
        foreach (['year', 'date', 'title'] as $field) {
            $value = $item[$field] ?? null;
            if (is_scalar($value) && preg_match('/\b(19|20)\d{2}\b/', (string) $value, $match)) {
                return $match[0];
            }
        }

        return null;
    }
}
