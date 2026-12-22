<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class InternetArchiveMovieProvider
{
    private const MIN_DURATION = 3600;

    private const MAX_FILE_BYTES = 2_147_483_648;

    private const STOP_WORDS = ['the', 'a', 'an', 'of', 'and'];

    private const REJECT = '/\b(trailer|teaser|featurette|interview|review|clip|clips|poster|image|promo|promotional|footage|test|behind the scenes|making of|analysis|reaction|scene|opening|logo|soundtrack|sound track|original score|film score|movie score|music album|music composer)\b/i';

    private const REJECT_DESCRIPTION = '/\b(soundtrack|sound track|music composer by|music composed by|original score by|movie score by)\b/i';

    /** @return array<int, array{site: string, title: string, url: string, poster: string, description: string}> */
    public function search(string $title): array
    {
        $terms = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $title);
        $terms = trim(preg_replace('/\s+/u', ' ', $terms));
        if ($terms === '') {
            return [];
        }

        $requestedYear = preg_match('/\b(19|20)\d{2}\b/', $terms, $yearMatch) ? $yearMatch[0] : null;
        $baseTitle = trim(preg_replace('/\b(19|20)\d{2}\b/', '', $terms));
        $normalizedSearch = $this->normalize($baseTitle);
        if ($normalizedSearch === '') {
            return [];
        }

        $titleTerms = array_values(array_filter(
            preg_split('/\s+/u', $baseTitle, -1, PREG_SPLIT_NO_EMPTY),
            fn (string $term): bool => ! in_array(mb_strtolower($term), self::STOP_WORDS, true),
        ));
        if ($titleTerms === []) {
            $titleTerms = preg_split('/\s+/u', $baseTitle, -1, PREG_SPLIT_NO_EMPTY);
        }
        $response = Http::connectTimeout(5)->timeout(15)->get('https://archive.org/advancedsearch.php', [
            'q' => 'mediatype:movies AND title:('.implode(' OR ', array_map(fn (string $term): string => '"'.$term.'"', $titleTerms)).')',
            'fl' => ['identifier', 'title', 'year', 'date', 'mediatype'],
            'rows' => 100,
            'output' => 'json',
        ]);
        if (! $response->successful()) {
            throw new RuntimeException(in_array($response->status(), [403, 429], true)
                ? 'ACCESS_BLOCKED: Internet Archive API returned HTTP '.$response->status().'.'
                : 'Internet Archive API returned HTTP '.$response->status().'.');
        }

        $candidates = collect($response->json('response.docs', []))->filter(function ($item) use ($normalizedSearch): bool {
            return is_array($item) && ($item['mediatype'] ?? null) === 'movies'
                && ! preg_match(self::REJECT, (string) ($item['title'] ?? ''))
                && $this->titleMatchScore((string) ($item['title'] ?? ''), $normalizedSearch) >= 65;
        })->sortByDesc(function ($item) use ($normalizedSearch, $requestedYear): int {
            $titleScore = $this->titleMatchScore((string) ($item['title'] ?? ''), $normalizedSearch);
            $yearScore = $requestedYear !== null && $this->itemYear($item) === $requestedYear ? 10 : 0;

            return $titleScore + $yearScore;
        })->take(20);

        $results = [];
        foreach ($candidates as $item) {
            $id = $item['identifier'] ?? null;
            $indexedTitle = $item['title'] ?? null;
            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9._-]+$/', $id) || ! is_string($indexedTitle)) {
                continue;
            }
            $metadata = $this->metadata($id);
            $movieMetadata = $metadata['metadata'] ?? [];
            if (! is_array($movieMetadata)) {
                continue;
            }
            $movieTitle = $movieMetadata['title'] ?? $indexedTitle;
            if (! is_string($movieTitle)) {
                continue;
            }
            $description = $movieMetadata['description'] ?? null;
            $descriptionText = is_array($description)
                ? implode(' ', array_filter($description, 'is_string'))
                : (is_string($description) ? $description : '');
            $files = $this->playableFiles($metadata['files'] ?? []);
            if (($movieMetadata['mediatype'] ?? null) !== 'movies'
                || $this->titleMatchScore($movieTitle, $normalizedSearch) < 65
                || preg_match(self::REJECT, $movieTitle)
                || preg_match(self::REJECT_DESCRIPTION, $descriptionText)
                || $files === []
                || ! $this->isReachable($id, $files[0]['name'])) {
                continue;
            }
            $results[] = [
                'site' => 'Internet Archive', 'title' => $movieTitle,
                'url' => 'https://archive.org/details/'.$id,
                'poster' => 'https://archive.org/services/img/'.$id,
                'description' => $this->shortDescription($description),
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
            && (int) ($file['size'] ?? 0) <= self::MAX_FILE_BYTES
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

    private function shortDescription(mixed $description): string
    {
        if (is_array($description)) {
            $description = implode(' ', array_filter($description, 'is_string'));
        }
        if (! is_string($description)) {
            return '';
        }

        $description = html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $description = trim(preg_replace('/\s+/u', ' ', $description));

        return Str::limit($description, 220);
    }

    private function normalize(string $title): string
    {
        $title = preg_replace('/\b(19|20)\d{2}\b/', '', mb_strtolower($title));

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title));
    }

    private function titleMatchScore(string $title, string $search): int
    {
        $normalized = $this->normalize($title);
        if ($normalized === '' || $search === '') {
            return 0;
        }
        if ($normalized === $search) {
            return 100;
        }
        if (preg_match('/^'.preg_quote($search, '/').' (?:[2-9]|ii|iii|iv|v)(?: |$)/u', $normalized)) {
            return 90;
        }

        $searchTokens = array_values(array_filter(
            explode(' ', $search),
            fn (string $token): bool => ! in_array($token, ['the', 'a', 'an', 'of', 'and'], true),
        ));
        $titleTokens = explode(' ', $normalized);
        if ($searchTokens !== []) {
            $coverage = count(array_intersect($searchTokens, $titleTokens)) / count($searchTokens);
            if ($coverage >= 0.75) {
                return (int) round(70 + ($coverage * 20));
            }
        }

        similar_text($search, $normalized, $similarity);

        return $similarity >= 72 ? (int) round($similarity * 0.75) : 0;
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
