<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class WikipediaMovieCatalog
{
    private const API = 'https://en.wikipedia.org/w/api.php';

    /** @return array<int, array{title: string, year: string, description: string, poster: ?string, details_url: string}> */
    public function search(string $query): array
    {
        $key = $this->normalize($query);
        if ($key === '') {
            return [];
        }

        return Cache::remember('movie-metadata:v4:'.hash('sha256', $key.'|'.($this->year($query) ?? '')), now()->addDay(),
            fn (): array => $this->fetch($query));
    }

    /** @return array<int, array{title: string, year: string, description: string, poster: ?string, details_url: string}> */
    private function fetch(string $query): array
    {
        $requestedYear = $this->year($query);
        $baseTitle = trim(preg_replace('/\s*\(?\b(?:19|20)\d{2}\b\)?\s*$/u', '', $query));
        $response = $this->request([
            'action' => 'query', 'generator' => 'search',
            'gsrsearch' => 'intitle:"'.str_replace('"', '', $baseTitle).'" film',
            'gsrlimit' => 30, 'prop' => 'extracts',
            'exintro' => 1, 'explaintext' => 1,
            'format' => 'json',
        ]);

        $movies = [];
        $pageTitles = [];
        foreach ($response['query']['pages'] ?? [] as $page) {
            if (! is_array($page) || ! is_string($page['title'] ?? null) || ! is_string($page['extract'] ?? null)) {
                continue;
            }
            $pageTitle = $page['title'];
            if (preg_match('/\((?:soundtrack|TV series|franchise|video game|disambiguation)\)/i', $pageTitle)) {
                continue;
            }
            $title = trim(preg_replace('/\s*\((?:(?:19|20)\d{2} )?film\)$/i', '', $pageTitle));
            $extract = trim(preg_replace('/\s+/u', ' ', $page['extract']));
            $firstSentence = Str::before($extract, '. ');
            if (! preg_match('/\bis an?\s+((?:19|20)\d{2})\b.{0,120}\bfilm\b/i', $firstSentence, $yearMatch)
                || ! $this->matches($title, $baseTitle)
                || ($requestedYear !== null && $requestedYear !== $yearMatch[1])
                || ($this->year($title) !== null && $this->year($title) !== $yearMatch[1])) {
                continue;
            }

            $key = $this->normalize($title).'|'.$yearMatch[1];
            $movies[$key] = [
                'title' => $title.' ('.$yearMatch[1].')',
                'year' => $yearMatch[1],
                'description' => Str::limit($extract, 260),
                'poster' => null,
                'details_url' => 'https://en.wikipedia.org/wiki/'.rawurlencode(str_replace(' ', '_', $pageTitle)),
            ];
            $pageTitles[$pageTitle] = ['key' => $key, 'title' => $title, 'year' => $yearMatch[1]];
        }

        if ($pageTitles !== []) {
            try {
                $pageImages = $this->request([
                    'action' => 'query', 'titles' => implode('|', array_keys($pageTitles)),
                    'prop' => 'images', 'imlimit' => 50, 'format' => 'json',
                ]);
                $posterFiles = [];
                foreach ($pageImages['query']['pages'] ?? [] as $imageList) {
                    $page = $pageTitles[$imageList['title'] ?? ''] ?? null;
                    if ($page === null) {
                        continue;
                    }
                    foreach ($imageList['images'] ?? [] as $image) {
                        $file = $image['title'] ?? null;
                        if (is_string($file) && $this->isPosterFile($file, $page['title'], $page['year'])) {
                            $posterFiles[$file] = $page['key'];
                            break;
                        }
                    }
                }
                if ($posterFiles !== []) {
                    $imageResponse = $this->request([
                        'action' => 'query', 'titles' => implode('|', array_keys($posterFiles)),
                        'prop' => 'imageinfo', 'iiprop' => 'url|size', 'iiurlwidth' => 400,
                        'format' => 'json',
                    ]);
                    foreach ($imageResponse['query']['pages'] ?? [] as $imagePage) {
                        $key = $posterFiles[$imagePage['title'] ?? ''] ?? null;
                        $info = $imagePage['imageinfo'][0] ?? null;
                        $url = $info['thumburl'] ?? $info['url'] ?? null;
                        if ($key !== null && isset($movies[$key]) && is_array($info)
                            && ($info['height'] ?? 0) >= 250
                            && ($info['height'] ?? 0) / max(1, $info['width'] ?? 1) >= 1.2
                            && is_string($url) && parse_url($url, PHP_URL_HOST) === 'upload.wikimedia.org'
                            && parse_url($url, PHP_URL_SCHEME) === 'https') {
                            $movies[$key]['poster'] = $url;
                        }
                    }
                }
            } catch (Throwable) {
                // Keep verified titles and descriptions when artwork is unavailable.
            }
        }

        $movies = array_values($movies);
        usort($movies, fn (array $left, array $right): int => strnatcasecmp($left['title'], $right['title']));

        return $movies;
    }

    /** @return array<string, mixed> */
    private function request(array $parameters): array
    {
        $response = Http::withUserAgent('FriendsLibrary/1.0 (https://friends.brand-makers.net)')
            ->connectTimeout(3)->timeout(8)->get(self::API, $parameters);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Movie metadata lookup is unavailable.');
        }

        return $response->json();
    }

    private function matches(string $candidate, string $query): bool
    {
        $normalizedCandidate = $this->normalize($candidate);
        $normalizedQuery = $this->normalize($query);
        if ($normalizedCandidate === $normalizedQuery) {
            return true;
        }
        if (! str_starts_with($normalizedCandidate, $normalizedQuery.' ')) {
            return false;
        }

        $suffix = substr($normalizedCandidate, strlen($normalizedQuery) + 1);

        return (ctype_digit($suffix) && (int) $suffix >= 2 && (int) $suffix <= 20)
            || str_starts_with(mb_strtolower($candidate), mb_strtolower($query).':');
    }

    private function isPosterFile(string $filename, string $title, string $year): bool
    {
        $name = preg_replace('/^File:/i', '', $filename);
        $fileYear = $this->year($name);
        $name = preg_replace('/\b(?:theatrical\s+)?poster\b/i', ' ', $name);
        $name = preg_replace('/\b(?:film|movie)\b/i', ' ', $name);
        $name = preg_replace('/\b(?:19|20)\d{2}\b/u', ' ', $name);

        return preg_match('/\.(?:jpe?g|png|webp)$/i', $name) === 1
            && preg_match('/\b(?:poster|theatrical)\b/i', $filename) === 1
            && ($fileYear === null || $fileYear === $year)
            && $this->normalize(pathinfo($name, PATHINFO_FILENAME)) === $this->normalize($title);
    }

    private function normalize(string $title): string
    {
        $title = mb_strtolower($title);
        $title = preg_replace('/\s*\((?:(?:19|20)\d{2} )?film\)$/u', '', $title);
        $title = preg_replace('/\s*\(?\b(?:19|20)\d{2}\b\)?\s*$/u', '', $title);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title));
    }

    private function year(string $value): ?string
    {
        return preg_match('/\b((?:19|20)\d{2})\b/u', $value, $match) ? $match[1] : null;
    }
}
