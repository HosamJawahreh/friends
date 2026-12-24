<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class MediaResponseUrlValidator
{
    private const MAX_REDIRECTS = 5;

    private const MAX_BYTES = 2_147_483_648;

    /** @param array<string, mixed> $variant
     * @return array<string, mixed>
     */
    public function validate(array $variant, string $fallbackReferer, ?array $exactHosts = null, bool $requirePartialRange = false, ?int $importId = null, ?array $hostPatterns = null): array
    {
        $url = $variant['url'] ?? null;
        if (! is_string($url) || ! $this->isApprovedUrl($url, $exactHosts, $hostPatterns)) {
            throw new RuntimeException('The media URL host is not approved.');
        }

        $referer = $this->safeHeaderValue($variant['referer'] ?? $fallbackReferer);
        $userAgent = $this->safeHeaderValue($variant['user_agent'] ?? '');
        $cookie = $this->safeHeaderValue($variant['cookie'] ?? '');
        $cookieHost = is_string($variant['cookie_host'] ?? null) ? strtolower($variant['cookie_host']) : '';
        $visited = [];

        for ($redirect = 0; $redirect <= self::MAX_REDIRECTS; $redirect++) {
            if (! $this->isApprovedUrl($url, $exactHosts, $hostPatterns) || isset($visited[$url])) {
                throw new RuntimeException('The media redirect chain is invalid.');
            }
            $visited[$url] = true;
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $headers = ['Range' => 'bytes=0-0'];
            if ($referer !== '') {
                $headers['Referer'] = $referer;
            }
            if ($userAgent !== '') {
                $headers['User-Agent'] = $userAgent;
            }
            if ($cookie !== '' && $cookieHost === $host) {
                $headers['Cookie'] = $cookie;
            }

            try {
                $response = Http::withOptions(['stream' => true])
                    ->connectTimeout(5)
                    ->timeout(15)
                    ->withoutRedirecting()
                    ->withHeaders($headers)
                    ->get($url);
            } catch (Throwable) {
                throw new RuntimeException('The media endpoint could not be reached.');
            }

            try {
                if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                    $location = $response->header('Location');
                    if (! is_string($location) || trim($location) === '' || $redirect === self::MAX_REDIRECTS) {
                        throw new RuntimeException('The media redirect chain is invalid.');
                    }

                    $url = $this->resolveRedirect($url, trim($location));
                    if (! $this->isApprovedUrl($url, $exactHosts, $hostPatterns)) {
                        $redirectTarget = parse_url($url);
                        $redirectHost = strtolower((string) ($redirectTarget['host'] ?? ''));
                        Log::notice('Movie media redirect rejected by exact host policy.', [
                            'provider' => $variant['provider'] ?? 'Movie source',
                            'import_id' => $importId,
                            'quality' => $variant['quality'] ?? null,
                            'source_host' => strtolower((string) parse_url((string) ($variant['url'] ?? ''), PHP_URL_HOST)),
                            'redirect_host' => $redirectHost !== '' ? $redirectHost : null,
                            'redirect_status' => $response->status(),
                            'redirect_scheme' => is_array($redirectTarget) ? strtolower((string) ($redirectTarget['scheme'] ?? '')) : null,
                            'redirect_port' => is_array($redirectTarget) ? ($redirectTarget['port'] ?? null) : null,
                            'host_allowlisted' => $redirectHost !== '' && $this->isHostAllowlisted($redirectHost, $exactHosts, $hostPatterns),
                        ]);
                        throw new RuntimeException('A media redirect host is not approved.');
                    }

                    continue;
                }

                if (! in_array($response->status(), [200, 206], true)) {
                    $responseContentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'), 2)[0]));
                    Log::notice('Movie media endpoint returned an error response.', [
                        'provider' => $variant['provider'] ?? 'Movie source',
                        'import_id' => $importId,
                        'quality' => $variant['quality'] ?? null,
                        'media_host' => $host,
                        'http_status' => $response->status(),
                        'content_type' => $responseContentType,
                    ]);

                    $message = match ($response->status()) {
                        419 => 'The download link expired. Search again and retry this quality.',
                        429 => 'The source is temporarily rate limiting this download. Wait a moment or choose another quality.',
                        default => 'The media endpoint returned HTTP '.$response->status().'. Try another quality or retry later.',
                    };

                    throw new RuntimeException($message);
                }

                $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'), 2)[0]));
                $contentDisposition = strtolower((string) $response->header('Content-Disposition'));
                $range = trim((string) $response->header('Content-Range'));
                $rangeLength = preg_match('/^bytes\s+0-0\/(\d+)$/i', $range, $matches) === 1 ? (int) $matches[1] : 0;
                $contentLength = $rangeLength > 0 ? $rangeLength : (int) $response->header('Content-Length', 0);
                $isMedia = str_starts_with($contentType, 'video/')
                    || ($contentType === 'application/octet-stream' && str_contains($contentDisposition, 'attachment'));

                if (($requirePartialRange && ($response->status() !== 206 || $rangeLength === 0))
                    || ! $isMedia || $contentLength < 10_000_000 || $contentLength > self::MAX_BYTES) {
                    throw new RuntimeException('The endpoint did not return a valid movie media response.');
                }

                return array_merge($variant, [
                    'url' => $url,
                    'server' => $host,
                    'content_type' => $contentType,
                    'content_length' => $contentLength,
                    'accept_ranges' => (string) $response->header('Accept-Ranges'),
                    'supports_range' => $response->status() === 206
                        || str_contains(strtolower((string) $response->header('Accept-Ranges')), 'bytes'),
                ]);
            } finally {
                $response->close();
            }
        }

        throw new RuntimeException('The media redirect chain exceeded its limit.');
    }

    private function isApprovedUrl(string $url, ?array $exactHosts = null, ?array $hostPatterns = null): bool
    {
        $parsed = parse_url($url);
        if (! is_array($parsed) || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https'
            || isset($parsed['user']) || isset($parsed['pass'])
            || (isset($parsed['port']) && (int) $parsed['port'] !== 443)) {
            return false;
        }

        $host = strtolower((string) ($parsed['host'] ?? ''));

        if ($host === '') {
            return false;
        }

        return $this->isHostAllowlisted($host, $exactHosts, $hostPatterns);
    }

    private function resolveRedirect(string $url, string $location): string
    {
        $target = parse_url($location);
        if (is_array($target) && isset($target['scheme'])) {
            return $location;
        }
        if (str_starts_with($location, '//')) {
            return 'https:'.$location;
        }

        $current = parse_url($url);
        $origin = 'https://'.($current['host'] ?? '');
        $path = $current['path'] ?? '/';
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        if (str_starts_with($location, '?')) {
            return $origin.$path.$location;
        }

        return $origin.substr($path, 0, (int) strrpos($path, '/') + 1).$location;
    }

    private function safeHeaderValue(mixed $value): string
    {
        return is_string($value) && ! str_contains($value, "\r") && ! str_contains($value, "\n")
            ? trim($value)
            : '';
    }

    private function isHostAllowlisted(string $host, ?array $exactHosts, ?array $hostPatterns): bool
    {
        if ($exactHosts !== null) {
            if (in_array($host, array_map('strtolower', $exactHosts), true)) {
                return true;
            }
        }

        $patterns = $hostPatterns ?? config('movie_imports.qfilm_media_host_patterns', []);
        foreach ($patterns as $pattern) {
            if (is_string($pattern) && preg_match($pattern, $host) === 1) {
                return true;
            }
        }

        if ($exactHosts !== null) {
            return false;
        }

        return collect(config('movie_imports.authorized_media_hosts', []))
            ->contains(fn (string $allowedHost): bool => $host === strtolower($allowedHost)
                || str_ends_with($host, '.'.strtolower($allowedHost)));
    }
}
