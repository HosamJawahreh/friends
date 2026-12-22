<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class InternetArchiveMovieProvider
{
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
            'fl' => ['identifier', 'title'],
            'rows' => 15,
            'output' => 'json',
        ]);
        if (! $response->successful()) {
            throw new RuntimeException(in_array($response->status(), [403, 429], true)
                ? 'ACCESS_BLOCKED: Internet Archive API returned HTTP '.$response->status().'.'
                : 'Internet Archive API returned HTTP '.$response->status().'.');
        }

        $results = [];
        foreach ($response->json('response.docs', []) as $item) {
            $id = $item['identifier'] ?? null;
            $name = $item['title'] ?? null;
            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9._-]+$/', $id) || ! is_string($name)) {
                continue;
            }
            $search = mb_strtolower($terms);
            $normalizedName = mb_strtolower(trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name)));
            if (! str_starts_with($normalizedName, $search)) {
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

    /** @return array{site: string, variants: array<int, array{quality: int, url: string}>} */
    public function resolve(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (parse_url($url, PHP_URL_HOST) !== 'archive.org' || ! preg_match('~^/details/([A-Za-z0-9._-]+)$~', $path ?: '', $match)) {
            throw new RuntimeException('Invalid Internet Archive movie URL.');
        }

        $response = Http::connectTimeout(5)->timeout(20)->get('https://archive.org/metadata/'.$match[1]);
        if (! $response->successful()) {
            throw new RuntimeException('Internet Archive metadata is unavailable.');
        }

        $files = collect($response->json('files', []))
            ->filter(fn ($file): bool => is_array($file)
                && is_string($file['name'] ?? null)
                && preg_match('/\.mp4$/i', $file['name'])
                && (int) ($file['size'] ?? 0) > 10_000_000
                && (int) ($file['size'] ?? 0) < 2_000_000_000)
            ->sortBy(fn ($file): int => abs((int) ($file['height'] ?? 720) - 720))
            ->values();

        return [
            'site' => 'Internet Archive',
            'variants' => $files->map(fn ($file): array => [
                'quality' => (int) ($file['height'] ?? 0),
                'url' => 'https://archive.org/download/'.$match[1].'/'.rawurlencode($file['name']),
            ])->all(),
        ];
    }
}
