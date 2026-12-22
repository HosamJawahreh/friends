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

    /** @return array<int, array{site: string, title: string, url: string, poster: ?string, description: string}> */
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

        $escapedTitle = addcslashes($baseTitle, '\\"');
        $response = Http::connectTimeout(5)->timeout(15)->get('https://archive.org/advancedsearch.php', [
            'q' => 'mediatype:movies AND title:"'.$escapedTitle.'"',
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

        $resultsByTitle = [];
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
            if ($this->hasSequelSuffix($indexedTitle, $normalizedSearch)
                && ! $this->hasSequelSuffix($movieTitle, $normalizedSearch)) {
                $movieTitle = $indexedTitle;
            }
            $metadataYear = $movieMetadata['year'] ?? null;
            if (is_scalar($metadataYear)
                && preg_match('/\b(19|20)\d{2}\b/', (string) $metadataYear, $yearMatch)
                && ! preg_match('/\b(19|20)\d{2}\b/', $movieTitle)) {
                $movieTitle .= ' ('.$yearMatch[0].')';
            }
            $description = $movieMetadata['description'] ?? null;
            $descriptionText = is_array($description)
                ? implode(' ', array_filter($description, 'is_string'))
                : (is_string($description) ? $description : '');
            $metadataFiles = $metadata['files'] ?? [];
            $files = $this->playableFiles($metadataFiles);
            if (($movieMetadata['mediatype'] ?? null) !== 'movies'
                || $this->titleMatchScore($movieTitle, $normalizedSearch) < 65
                || preg_match(self::REJECT, $movieTitle)
                || preg_match(self::REJECT_DESCRIPTION, $descriptionText)
                || $files === []
                || $this->hasMultipleMovieFileTitles($files)
                || ! $this->isReachable($id, $files[0]['name'])) {
                continue;
            }
            $titleKey = implode(' ', $this->titleTokens($movieTitle));
            $poster = $this->posterUrl($id, $metadataFiles);
            $result = [
                'site' => 'Internet Archive', 'title' => $movieTitle,
                'url' => 'https://archive.org/details/'.$id,
                'poster' => $poster,
                'description' => $this->shortDescription($description),
            ];
            if (isset($resultsByTitle[$titleKey])) {
                $existing = $resultsByTitle[$titleKey];
                $existingTitleLength = mb_strlen($existing['title']);
                $movieTitleLength = mb_strlen($movieTitle);
                if ($existingTitleLength > $movieTitleLength
                    || ($existingTitleLength === $movieTitleLength && $existing['poster'] !== null)) {
                    if ($existing['poster'] === null && $poster !== null) {
                        $resultsByTitle[$titleKey]['poster'] = $poster;
                    }

                    continue;
                }
                if ($existing['poster'] !== null && $poster === null) {
                    $result['poster'] = $existing['poster'];
                }
            }
            $resultsByTitle[$titleKey] = $result;
        }

        return array_values($resultsByTitle);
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
        $playableFiles = $this->playableFiles($metadata['files'] ?? []);
        if ($this->hasMultipleMovieFileTitles($playableFiles)) {
            throw new RuntimeException('This Archive item contains multiple movie titles and cannot be imported as one film.');
        }
        $files = collect($playableFiles)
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
        if (! $response->successful()) {
            throw new RuntimeException('Internet Archive metadata request returned HTTP '.$response->status().'.');
        }
        if (! is_array($response->json())) {
            throw new RuntimeException('Internet Archive metadata response was invalid.');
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
        $title = mb_strtolower($title);
        $title = preg_replace('/\s*\(\s*(?:19|20)\d{2}\s*\)\s*$/u', '', $title);
        if (preg_match('/\s+(?:19|20)\d{2}$/u', $title, $yearMatch)) {
            $titleWithoutYear = substr($title, 0, -strlen($yearMatch[0]));
            $lastToken = mb_strtolower(Str::afterLast(trim($titleWithoutYear), ' '));
            if (preg_match('/^(?:[1-9]\d?|ii|iii|iv|v)$/', $lastToken)) {
                $title = $titleWithoutYear;
            }
        }

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title));
    }

    private function titleMatchScore(string $title, string $search): int
    {
        $titleTokens = $this->titleTokens($title);
        $searchTokens = $this->titleTokens($search);
        if ($titleTokens === [] || $searchTokens === []) {
            return 0;
        }
        if ($titleTokens === $searchTokens) {
            return 100;
        }
        if ($this->hasSequelSuffix($title, $search)) {
            return 90;
        }

        return 0;
    }

    private function posterUrl(string $id, mixed $files): ?string
    {
        if (! is_array($files)) {
            return null;
        }

        foreach ($files as $file) {
            if (! is_array($file) || ! is_string($file['name'] ?? null)) {
                continue;
            }

            $name = $file['name'];
            $size = filter_var($file['size'] ?? null, FILTER_VALIDATE_INT);
            if (! preg_match('/\.(?:jpe?g|png|webp)$/i', $name)
                || ! preg_match('/(?:^|[._\s-])(?:poster|cover)(?:[._\s-]|$)/i', basename($name))
                || ! is_int($size) || $size < 1 || $size > 8_000_000) {
                continue;
            }

            $width = (int) ($file['width'] ?? 0);
            $height = (int) ($file['height'] ?? 0);
            if ($width > 0 && $height > 0 && $height < $width) {
                continue;
            }

            $encodedName = implode('/', array_map('rawurlencode', explode('/', $name)));

            return 'https://archive.org/download/'.$id.'/'.$encodedName;
        }

        return null;
    }

    /** @param array<int, array<string, mixed>> $files */
    private function hasMultipleMovieFileTitles(array $files): bool
    {
        $titles = [];
        foreach ($files as $file) {
            $filename = $file['name'] ?? null;
            if (! is_string($filename)) {
                continue;
            }

            $title = pathinfo($filename, PATHINFO_FILENAME);
            $title = preg_replace('/(?:[._\s-]+)(?:2160p?|1440p?|1080p?|720p?|480p?|360p?|4k|bluray|blu-ray|web[- ]?dl|webrip|x26[45]|h26[45]|hevc|aac|compressed)(?:[._\s-].*)?$/iu', '', $title);
            $key = implode(' ', $this->titleTokens($title));
            if ($key !== '') {
                $titles[$key] = true;
            }
        }

        return count($titles) > 1;
    }

    /** @return array<int, string> */
    private function titleTokens(string $title): array
    {
        return array_values(array_filter(
            explode(' ', $this->normalize($title)),
            fn (string $token): bool => ! in_array($token, self::STOP_WORDS, true),
        ));
    }

    private function hasSequelSuffix(string $title, string $search): bool
    {
        $titleTokens = $this->titleTokens($title);
        $searchTokens = $this->titleTokens($search);
        if (count($titleTokens) !== count($searchTokens) + 1
            || array_slice($titleTokens, 0, count($searchTokens)) !== $searchTokens) {
            return false;
        }

        $suffix = $titleTokens[count($searchTokens)];

        return (ctype_digit($suffix) && (int) $suffix > 0 && (int) $suffix <= 99)
            || in_array($suffix, ['ii', 'iii', 'iv', 'v'], true);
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
