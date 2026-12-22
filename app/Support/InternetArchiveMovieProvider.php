<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class InternetArchiveMovieProvider
{
    private const MIN_DURATION = 3600;

    private const MAX_FILE_BYTES = 2_147_483_648;

    private const STOP_WORDS = ['the', 'a', 'an', 'of', 'and'];

    private const REJECT = '/\b(trailer|teaser|featurette|interview|review|clip|clips|poster|image|promo|promotional|footage|test|behind the scenes|making of|analysis|reaction|scene|opening|logo|soundtrack|sound track|original score|film score|movie score|music album|music composer)\b/i';

    private const REJECT_DESCRIPTION = '/\b(trailer|teaser|featurette|interview|review|clips?|promo|promotional|footage|behind the scenes|making of|analysis|reaction|opening logos?|soundtrack|sound track|music album|music video|music by|music comp(?:oser|user)|composer(?: by|:)|composed by|original score by|film score by|movie score by)\b/i';

    private const VIDEO_FORMAT = '/\b(?:mpeg[\s-]?[124]|matroska|mkv|avi|quicktime|mov|webm|m4v|mp4|avc|h\.?264|hevc|h\.?265|video)\b/i';

    private const AUDIO_FORMAT = '/\b(?:audio|mp3|mp2|flac|vorbis|opus|soundtrack|music)\b/i';

    private const VIDEO_EXTENSION = '/\.(?:mp4|m4v|mkv|avi|mov|webm)$/i';

    private ?PendingRequest $httpClient = null;

    /** @return array<int, array{site: string, title: string, url: string, poster: ?string, description: string, source_file: string, file_extension: string, file_format: ?string, file_size: int, duration: float}> */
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
        $documentSearch = $this->normalize($this->withoutSequelSuffix($baseTitle));
        if ($normalizedSearch === '' || $documentSearch === '') {
            return [];
        }

        $escapedTitle = addcslashes($this->withoutSequelSuffix($baseTitle), '\\"');
        $searchDeadline = microtime(true) + (int) config('movie_imports.archive.search_budget_seconds', 75);
        $response = $this->archiveRequest(
            'https://archive.org/advancedsearch.php',
            'GET',
            'search_timeout_seconds',
            [
                'q' => 'title:"'.$escapedTitle.'" AND mediatype:movies',
                'fl' => ['identifier', 'title', 'year', 'date', 'description', 'mediatype', 'collection', 'licenseurl', 'format', 'size', 'runtime'],
                'rows' => 100,
                'output' => 'json',
            ],
            $searchDeadline,
        );
        if (! $response->successful()) {
            throw new RuntimeException(in_array($response->status(), [403, 429], true)
                ? 'ACCESS_BLOCKED: Internet Archive API returned HTTP '.$response->status().'.'
                : 'Internet Archive API returned HTTP '.$response->status().'.');
        }

        $items = collect($response->json('response.docs', []))->filter(function ($item) use ($documentSearch): bool {
            return is_array($item) && ($item['mediatype'] ?? null) === 'movies'
                && ! preg_match(self::REJECT, (string) ($item['title'] ?? ''))
                && $this->titleMatchScore((string) ($item['title'] ?? ''), $documentSearch) >= 65;
        })->sortByDesc(function ($item) use ($documentSearch): int {
            return $this->titleMatchScore((string) ($item['title'] ?? ''), $documentSearch);
        })->take(20);

        $results = [];
        $hadTransientFailure = false;
        foreach ($items as $item) {
            $id = $item['identifier'] ?? null;
            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9._-]+$/', $id)) {
                continue;
            }
            try {
                $metadata = $this->metadata($id, $searchDeadline);
            } catch (RuntimeException $exception) {
                if (! $this->isTimeoutFailure($exception)) {
                    throw $exception;
                }

                $hadTransientFailure = true;

                continue;
            }
            $movieMetadata = $metadata['metadata'] ?? [];
            if (! is_array($movieMetadata) || ($movieMetadata['mediatype'] ?? null) !== 'movies') {
                continue;
            }
            $movieTitle = $movieMetadata['title'] ?? null;
            if (! is_string($movieTitle) || trim($movieTitle) === '' || preg_match(self::REJECT, $movieTitle)) {
                continue;
            }
            $description = $movieMetadata['description'] ?? null;
            $descriptionText = is_array($description)
                ? implode(' ', array_filter($description, 'is_string'))
                : (is_string($description) ? $description : '');
            if (preg_match(self::REJECT_DESCRIPTION, $descriptionText)) {
                continue;
            }
            $metadataFiles = $metadata['files'] ?? [];
            if (! is_array($metadataFiles)) {
                continue;
            }
            $playableFiles = $this->playableFiles($metadataFiles);
            if ($playableFiles === []) {
                continue;
            }
            $metadataYear = $this->metadataYear($movieMetadata, $movieTitle);
            try {
                $movieCandidates = $this->movieFileCandidates($id, $movieTitle, $metadataYear, $playableFiles, $searchDeadline);
            } catch (RuntimeException $exception) {
                if (! $this->isTimeoutFailure($exception)) {
                    throw $exception;
                }

                $hadTransientFailure = true;

                continue;
            }
            if ($movieCandidates === []) {
                continue;
            }

            $poster = count($movieCandidates) === 1
                && $this->hasSingleMovieFileGroup($movieTitle, $metadataYear, $playableFiles)
                ? $this->posterUrl($id, $searchDeadline)
                : null;
            foreach ($movieCandidates as $candidate) {
                if ($this->titleMatchScore($candidate['title'], $normalizedSearch) < 65
                    || ($requestedYear !== null && $candidate['year'] !== $requestedYear)) {
                    continue;
                }

                $releaseYear = $candidate['year'];
                $displayTitle = $this->displayMovieTitle($candidate['title'], $movieTitle)
                    .($releaseYear === null ? '' : ' ('.$releaseYear.')');
                $sameItemMovie = $this->sameMovieTitle($candidate['title'], $movieTitle);
                $candidateDescription = count($movieCandidates) === 1 || $sameItemMovie
                    ? $this->shortDescription($description)
                    : '';
                $file = $candidate['file'];
                $results[] = [
                    'site' => 'Internet Archive',
                    'title' => $displayTitle,
                    'url' => $this->downloadUrl($id, $file['name']),
                    'poster' => $poster,
                    'description' => $candidateDescription,
                    'source_file' => $file['name'],
                    'file_extension' => strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)),
                    'file_format' => is_string($file['format'] ?? null) ? $file['format'] : null,
                    'file_size' => (int) ($file['size'] ?? 0),
                    'duration' => $this->duration($file['length'] ?? null),
                ];
            }
        }

        if ($results === [] && $hadTransientFailure) {
            throw new RuntimeException('TIMEOUT: Internet Archive candidates could not be fully verified before the request deadline.');
        }

        return $this->deduplicateMovies($results);
    }

    /** Keep one playable file per film while preserving distinct release years. */
    private function deduplicateMovies(array $results): array
    {
        $groups = [];
        foreach ($results as $result) {
            $title = (string) $result['title'];
            $year = $this->explicitYear($title);
            $key = $this->normalize($title);
            $groups[$key][$year ?? 'unknown'][] = $result;
        }

        $movies = [];
        foreach ($groups as $years) {
            // A yearless upload can join a dated film only when that identity is unambiguous.
            $knownYears = array_keys(array_diff_key($years, ['unknown' => true]));
            if (count($knownYears) === 1 && isset($years['unknown'])) {
                $years[$knownYears[0]] = array_merge($years[$knownYears[0]], $years['unknown']);
                unset($years['unknown']);
            }

            foreach ($years as $year => $copies) {
                usort($copies, fn (array $left, array $right): int => $this->candidateScore($right) <=> $this->candidateScore($left));
                $best = $copies[0];
                $poster = collect($copies)->first(fn (array $copy): bool => ! empty($copy['poster']))['poster'] ?? null;
                if ($poster !== null) {
                    $best['poster'] = $poster;
                }
                if ($year !== 'unknown' && $this->explicitYear($best['title']) === null) {
                    $best['title'] .= ' ('.$year.')';
                }
                $movies[] = $best;
            }
        }

        usort($movies, fn (array $left, array $right): int => strnatcasecmp($left['title'], $right['title']));

        return $movies;
    }

    private function candidateScore(array $candidate): int
    {
        $score = $this->explicitYear($candidate['title']) !== null ? 100 : 0;
        $score += ! empty($candidate['poster']) ? 40 : 0;
        $score += (int) min(25, floor(((float) ($candidate['duration'] ?? 0)) / 600));

        return $score;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function archiveRequest(string $url, string $method, string $timeoutKey, array $query = [], ?float $deadline = null): Response
    {
        $configuredTimeout = max(1, (int) config('movie_imports.archive.'.$timeoutKey, 15));
        $configuredConnectTimeout = max(1, (int) config('movie_imports.archive.connect_timeout_seconds', 10));
        $attempts = max(1, min(4, (int) config('movie_imports.archive.retry_attempts', 3)));
        $this->httpClient ??= Http::connectTimeout($configuredConnectTimeout)->timeout($configuredTimeout);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $timeout = $configuredTimeout;
            if ($deadline !== null) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    throw new RuntimeException('TIMEOUT: Internet Archive search exceeded its configured time budget.');
                }

                $timeout = min($timeout, max(1, (int) ceil($remaining)));
            }

            $this->httpClient
                ->connectTimeout(min($configuredConnectTimeout, $timeout))
                ->timeout($timeout);

            try {
                $response = match ($method) {
                    'GET' => $this->httpClient->get($url, $query),
                    'HEAD' => $this->httpClient->head($url),
                    default => throw new RuntimeException('Unsupported Internet Archive HTTP method.'),
                };
            } catch (ConnectionException $exception) {
                if ($attempt === $attempts) {
                    throw new RuntimeException(
                        'TIMEOUT: Internet Archive request failed after bounded network retries.',
                        previous: $exception,
                    );
                }

                usleep(min(1_000_000, 250_000 * (2 ** ($attempt - 1))));

                continue;
            }

            if ($response->serverError() || $response->status() === 408) {
                if ($attempt === $attempts) {
                    throw new RuntimeException('TIMEOUT: Internet Archive returned HTTP '.$response->status().' after bounded retries.');
                }

                usleep(min(1_000_000, 250_000 * (2 ** ($attempt - 1))));

                continue;
            }

            return $response;
        }

        throw new RuntimeException('TIMEOUT: Internet Archive request exhausted its retry budget.');
    }

    private function isTimeoutFailure(RuntimeException $exception): bool
    {
        return str_starts_with($exception->getMessage(), 'TIMEOUT:');
    }

    /** @return array{site: string, variants: array<int, array{quality: int, url: string, duration: float}>} */
    public function resolve(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== 'archive.org'
            || parse_url($url, PHP_URL_QUERY) !== null
            || parse_url($url, PHP_URL_FRAGMENT) !== null) {
            throw new RuntimeException('Invalid Internet Archive movie URL.');
        }

        $identifier = null;
        $requestedFile = null;
        if (is_string($path) && preg_match('~^/details/([A-Za-z0-9._-]+)$~', $path, $match)) {
            $identifier = $match[1];
        } elseif (is_string($path) && preg_match('~^/download/([A-Za-z0-9._-]+)/(.+)$~', $path, $match)) {
            $identifier = $match[1];
            $requestedFile = rawurldecode($match[2]);
        } else {
            throw new RuntimeException('Invalid Internet Archive movie URL.');
        }

        if (! is_string($identifier)) {
            throw new RuntimeException('Invalid Internet Archive movie URL.');
        }

        $metadata = $this->metadata($identifier);
        $movieMetadata = $metadata['metadata'] ?? [];
        $movieTitle = is_array($movieMetadata) ? ($movieMetadata['title'] ?? null) : null;
        $description = is_array($movieMetadata) ? ($movieMetadata['description'] ?? null) : null;
        $descriptionText = is_array($description)
            ? implode(' ', array_filter($description, 'is_string'))
            : (is_string($description) ? $description : '');
        if (! is_array($movieMetadata)
            || ($movieMetadata['mediatype'] ?? null) !== 'movies'
            || ! is_string($movieTitle)
            || preg_match(self::REJECT, $movieTitle)
            || preg_match(self::REJECT_DESCRIPTION, $descriptionText)) {
            throw new RuntimeException('The Archive item is not a feature film.');
        }
        $metadataFiles = $metadata['files'] ?? [];
        $playableFiles = is_array($metadataFiles) ? $this->playableFiles($metadataFiles) : [];
        if ($playableFiles === []) {
            throw new RuntimeException('The Archive item does not contain a playable feature film.');
        }
        if ($requestedFile !== null) {
            $requestedMovieFile = collect($playableFiles)->first(
                fn (array $file): bool => $file['name'] === $requestedFile,
            );
            $parsedFile = $requestedMovieFile === null
                ? null
                : $this->parseMovieFilename($requestedMovieFile['name']);
            if ($requestedMovieFile === null
                || $parsedFile === null
                || ! $this->sameMovieFranchise($parsedFile['title'], $movieTitle)
                || ! $this->hasConsistentFileYear($parsedFile, $movieTitle, $this->metadataYear($movieMetadata, $movieTitle))) {
                throw new RuntimeException('The selected Archive file is no longer a verified feature film.');
            }
            $playableFiles = [$requestedMovieFile];
        } elseif ($this->hasMultipleMovieFileTitles($playableFiles)) {
            throw new RuntimeException('This Archive item contains multiple movie titles and cannot be imported as one film.');
        }
        $files = collect($playableFiles)
            ->sortBy(fn ($file): int => abs((int) ($file['height'] ?? 720) - 720))
            ->values();

        return [
            'site' => 'Internet Archive',
            'variants' => $files->map(fn ($file): array => [
                'quality' => (int) ($file['height'] ?? 0),
                'url' => $this->downloadUrl($identifier, $file['name']),
                'duration' => $this->duration($file['length'] ?? null),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function metadata(string $id, ?float $deadline = null): array
    {
        $response = $this->archiveRequest(
            'https://archive.org/metadata/'.$id,
            'GET',
            'metadata_timeout_seconds',
            deadline: $deadline,
        );
        if (! $response->successful()) {
            $prefix = in_array($response->status(), [403, 429], true) ? 'ACCESS_BLOCKED: ' : '';

            throw new RuntimeException($prefix.'Internet Archive metadata request returned HTTP '.$response->status().'.');
        }
        if (! is_array($response->json())) {
            throw new RuntimeException('Internet Archive metadata response was invalid.');
        }

        return $response->json();
    }

    /** @param array<string, mixed> $file */
    private function isReachable(string $id, array $file, ?float $deadline = null): bool
    {
        $response = $this->archiveRequest(
            $this->downloadUrl($id, $file['name']),
            'HEAD',
            'file_timeout_seconds',
            deadline: $deadline,
        );
        if (in_array($response->status(), [403, 429], true)) {
            throw new RuntimeException('ACCESS_BLOCKED: Internet Archive movie file returned HTTP '.$response->status().'.');
        }
        $contentType = mb_strtolower(trim(explode(';', $response->header('Content-Type', ''))[0]));
        $hasVideoFormat = $this->hasVideoFormat($file['format'] ?? null);
        $hasKnownVideoFormat = is_string($file['format'] ?? null)
            && trim($file['format']) !== ''
            && $hasVideoFormat;

        return $response->successful()
            && (str_starts_with($contentType, 'video/')
                || ($contentType === 'application/octet-stream' && $hasKnownVideoFormat));
    }

    /** @param array<int, mixed> $files
     * @return array<int, array<string, mixed>>
     */
    private function playableFiles(array $files): array
    {
        return array_values(array_filter($files, fn (mixed $file): bool => is_array($file)
            && is_string($file['name'] ?? null)
            && preg_match(self::VIDEO_EXTENSION, $file['name'])
            && ! preg_match(self::REJECT, $file['name'])
            && $this->hasVideoFormat($file['format'] ?? null)
            && (int) ($file['size'] ?? 0) > 10_000_000
            && (int) ($file['size'] ?? 0) <= self::MAX_FILE_BYTES
            && $this->duration($file['length'] ?? null) >= self::MIN_DURATION));
    }

    /**
     * @param  array<int, array<string, mixed>>  $files
     * @return array<int, array{title: string, year: ?string, file: array<string, mixed>}>
     */
    private function movieFileCandidates(string $id, string $itemTitle, ?string $itemYear, array $files, ?float $deadline = null): array
    {
        $groups = [];
        $seenFiles = [];
        foreach ($files as $file) {
            $filename = $file['name'] ?? null;
            if (! is_string($filename)) {
                continue;
            }
            $parsedTitle = $this->parseMovieFilename($filename);
            if ($parsedTitle === null || ! $this->sameMovieFranchise($parsedTitle['title'], $itemTitle)) {
                continue;
            }

            $sameTitle = $this->sameMovieTitle($parsedTitle['title'], $itemTitle);
            if (! $this->hasConsistentFileYear($parsedTitle, $itemTitle, $itemYear)) {
                continue;
            }
            $year = $parsedTitle['year'] ?? ($sameTitle ? $itemYear : null);
            $titleKey = implode(' ', $this->titleTokens($parsedTitle['title'])).'|'.($year ?? '');
            $fileKey = $this->fileIdentity($id, $file);
            if (isset($seenFiles[$fileKey])) {
                continue;
            }
            $seenFiles[$fileKey] = true;
            $groups[$titleKey][] = [
                'title' => $parsedTitle['title'],
                'year' => $year,
                'file' => $file,
            ];
        }

        $candidates = [];
        $hadTransientFailure = false;
        foreach ($groups as $group) {
            usort($group, function (array $left, array $right): int {
                $resolution = (int) ($right['file']['height'] ?? 0) <=> (int) ($left['file']['height'] ?? 0);
                if ($resolution !== 0) {
                    return $resolution;
                }
                $size = (int) ($right['file']['size'] ?? 0) <=> (int) ($left['file']['size'] ?? 0);
                if ($size !== 0) {
                    return $size;
                }

                return mb_strlen($left['file']['name']) <=> mb_strlen($right['file']['name']);
            });

            foreach ($group as $candidate) {
                try {
                    $reachable = $this->isReachable($id, $candidate['file'], $deadline);
                } catch (RuntimeException $exception) {
                    if (! $this->isTimeoutFailure($exception)) {
                        throw $exception;
                    }

                    $hadTransientFailure = true;

                    continue;
                }
                if (! $reachable) {
                    continue;
                }

                $candidates[] = $candidate;
                break;
            }
        }

        if ($candidates === [] && $hadTransientFailure) {
            throw new RuntimeException('TIMEOUT: Internet Archive video inspection failed after bounded network retries.');
        }

        return $candidates;
    }

    /**
     * @param  array{title: string, year: ?string}  $parsedTitle
     */
    private function hasConsistentFileYear(array $parsedTitle, string $itemTitle, ?string $itemYear): bool
    {
        return ! $this->sameMovieTitle($parsedTitle['title'], $itemTitle)
            || $parsedTitle['year'] === null
            || $itemYear === null
            || $parsedTitle['year'] === $itemYear;
    }

    /**
     * @param  array<int, array<string, mixed>>  $files
     */
    private function hasSingleMovieFileGroup(string $itemTitle, ?string $itemYear, array $files): bool
    {
        $groups = [];
        foreach ($files as $file) {
            $filename = $file['name'] ?? null;
            if (! is_string($filename)) {
                continue;
            }
            $parsedTitle = $this->parseMovieFilename($filename);
            if ($parsedTitle === null) {
                continue;
            }
            $year = $parsedTitle['year']
                ?? ($this->sameMovieTitle($parsedTitle['title'], $itemTitle) ? $itemYear : null);
            $key = implode(' ', $this->titleTokens($parsedTitle['title'])).'|'.($year ?? '');
            $groups[$key] = true;
        }

        return count($groups) === 1;
    }

    /**
     * @return array{title: string, year: ?string}|null
     */
    private function parseMovieFilename(string $filename): ?array
    {
        if (! preg_match(self::VIDEO_EXTENSION, $filename)) {
            return null;
        }

        $title = pathinfo($filename, PATHINFO_FILENAME);
        $year = $this->explicitYear($title);
        $title = preg_replace('/(?<!\d)(?:19|20)\d{2}(?!\d)/u', ' ', $title);
        $title = preg_replace('/[\[(][^)\]]*[a-z0-9-]+\.(?:com|net|org|co\.[a-z]{2,})[^)\]]*[\])]/iu', ' ', $title);
        $title = preg_replace('/(?:[._\s-]+)ia$/iu', '', $title);
        $title = preg_replace('/(?:[._\s-]+)(?:2160p?|1440p?|1080p?|720p?|480p?|360p?|4k|bluray|blu-ray|web[- ]?dl|webrip|x26[45]|h26[45]|hevc|aac|compressed)(?:[._\s-].*)?$/iu', '', $title);
        $title = str_replace(['_', '.'], ' ', $title);
        $title = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', $title)));
        if ($title === '') {
            return null;
        }

        return ['title' => $title, 'year' => $year];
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

        if (mb_strlen($description) < 35
            || preg_match('/\b(this is a file|uploaded by|download(?: the)? (?:file|video)|internet archive|archive item|watch online|full movie|free download|please subscribe)\b/i', $description)) {
            return '';
        }

        return Str::limit($description, 220);
    }

    private function normalize(string $title): string
    {
        $title = mb_strtolower($title);
        $title = preg_replace('/\s*(?:\(\s*)?(?:19|20)\d{2}\s*\)?\s*$/u', '', $title);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title));
    }

    private function hasVideoFormat(mixed $format): bool
    {
        if ($format === null || $format === '') {
            return true;
        }
        if (! is_string($format)) {
            return false;
        }

        return preg_match(self::VIDEO_FORMAT, $format) === 1
            && preg_match(self::AUDIO_FORMAT, $format) !== 1;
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

    private function posterUrl(string $id, ?float $deadline = null): ?string
    {
        $url = 'https://archive.org/services/img/'.$id;
        try {
            $response = $this->archiveRequest(
                $url,
                'GET',
                'poster_timeout_seconds',
                deadline: $deadline,
            );
            $contentType = mb_strtolower(trim(explode(';', $response->header('Content-Type', ''))[0]));
            if (! $response->successful()
                || ! str_starts_with($contentType, 'image/')
                || strlen($response->body()) > 8_000_000) {
                return null;
            }

            $image = @getimagesizefromstring($response->body());
            if ($image === false
                || $image[0] < 250
                || $image[1] < 350
                || $image[1] / $image[0] < 1.2
                || ! is_string($image['mime'] ?? null)
                || $contentType !== $image['mime']) {
                return null;
            }

            return $url;
        } catch (\Throwable) {
            return null;
        }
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
            $parsedTitle = $this->parseMovieFilename($filename);
            if ($parsedTitle !== null) {
                $key = implode(' ', $this->titleTokens($parsedTitle['title'])).'|'.($parsedTitle['year'] ?? '');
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
        return $this->sequelSuffix($title, $search) !== null;
    }

    private function sequelSuffix(string $title, string $search): ?string
    {
        $titleTokens = $this->titleTokens($title);
        $searchTokens = $this->titleTokens($search);
        if (count($titleTokens) !== count($searchTokens) + 1
            || array_slice($titleTokens, 0, count($searchTokens)) !== $searchTokens) {
            return null;
        }

        $suffix = $titleTokens[count($searchTokens)];

        return (ctype_digit($suffix) && (int) $suffix > 0 && (int) $suffix <= 99)
            || in_array($suffix, ['ii', 'iii', 'iv', 'v'], true)
            ? $suffix
            : null;
    }

    private function withoutSequelSuffix(string $title): string
    {
        $base = preg_replace('/\s+(?:[1-9]|[1-9]\d|ii|iii|iv|v)\s*$/iu', '', trim($title));

        return is_string($base) && $base !== '' ? $base : $title;
    }

    /** @return array<int, string> */
    private function franchiseTokens(string $title): array
    {
        $tokens = $this->titleTokens($title);
        if ($tokens !== [] && $this->isSequelToken($tokens[array_key_last($tokens)])) {
            array_pop($tokens);
        }

        return $tokens;
    }

    private function isSequelToken(string $token): bool
    {
        return (ctype_digit($token) && (int) $token > 0 && (int) $token <= 99)
            || in_array($token, ['ii', 'iii', 'iv', 'v'], true);
    }

    private function sameMovieFranchise(string $firstTitle, string $secondTitle): bool
    {
        $firstTokens = $this->franchiseTokens($firstTitle);

        return $firstTokens !== [] && $firstTokens === $this->franchiseTokens($secondTitle);
    }

    private function sameMovieTitle(string $firstTitle, string $secondTitle): bool
    {
        $firstTokens = $this->titleTokens($firstTitle);

        return $firstTokens !== [] && $firstTokens === $this->titleTokens($secondTitle);
    }

    private function displayMovieTitle(string $candidateTitle, string $itemTitle): string
    {
        $parsedItemTitle = $this->parseMovieFilename($itemTitle.'.mp4');
        if ($parsedItemTitle === null) {
            return Str::title(str_replace('-', ' ', $candidateTitle));
        }
        if ($this->sameMovieTitle($candidateTitle, $parsedItemTitle['title'])) {
            return $parsedItemTitle['title'];
        }

        $itemBaseTitle = $this->withoutSequelSuffix($parsedItemTitle['title']);
        $candidateTokens = $this->titleTokens($candidateTitle);
        $itemBaseTokens = $this->titleTokens($itemBaseTitle);
        if ($this->sameMovieFranchise($candidateTitle, $parsedItemTitle['title'])
            && count($candidateTokens) === count($itemBaseTokens) + 1
            && array_slice($candidateTokens, 0, count($itemBaseTokens)) === $itemBaseTokens) {
            $candidateSuffix = $candidateTokens[array_key_last($candidateTokens)];
            if (in_array($candidateSuffix, ['ii', 'iii', 'iv', 'v'], true)) {
                $candidateSuffix = Str::upper($candidateSuffix);
            }

            return $itemBaseTitle.' '.$candidateSuffix;
        }

        if ($this->sameMovieFranchise($candidateTitle, $parsedItemTitle['title'])) {
            return $itemBaseTitle;
        }

        return Str::title(str_replace('-', ' ', $candidateTitle));
    }

    /** @param array<string, mixed> $metadata */
    private function metadataYear(array $metadata, string $title): ?string
    {
        return $this->explicitYear($metadata['year'] ?? null) ?? $this->explicitYear($title);
    }

    private function explicitYear(mixed $value): ?string
    {
        return is_scalar($value) && preg_match('/(?<!\d)(19|20)\d{2}(?!\d)/', (string) $value, $match)
            ? $match[0]
            : null;
    }

    /** @param array<string, mixed> $file */
    private function fileIdentity(string $id, array $file): string
    {
        return hash('sha256', implode("\0", [
            $id,
            (string) ($file['name'] ?? ''),
            (string) ($file['size'] ?? ''),
            (string) $this->duration($file['length'] ?? null),
            mb_strtolower((string) ($file['format'] ?? '')),
        ]));
    }

    private function downloadUrl(string $id, string $filename): string
    {
        return 'https://archive.org/download/'.$id.'/'.rawurlencode($filename);
    }
}
