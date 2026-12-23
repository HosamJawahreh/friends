<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OracleMovieImportController extends Controller
{
    /** @var list<string> */
    private const POSTER_HOSTS = [
        'images.aflaam.com', 'aflaam.com', 'web6.topcinema.fan', 'topcineema.com',
        'web.topcineema.com', 'topcineema.guru', 'mycima.fly', 'image.tmdb.org',
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'in:Aflaam,MyCima,TopCinema'],
            'external_id' => ['required', 'string', 'max:255'],
            'source_url' => ['required', 'string', 'url', 'max:2048'],
            'title' => ['required', 'string', 'min:1', 'max:255'],
            'original_title' => ['nullable', 'string', 'max:255'],
            'year' => ['nullable', 'integer', 'min:1870', 'max:'.((int) date('Y') + 5)],
            'description' => ['nullable', 'string', 'max:5000'],
            'poster_url' => ['nullable', 'string', 'url', 'max:2048'],
            'genres' => ['sometimes', 'array', 'max:30'],
            'genres.*' => ['string', 'max:100'],
            'director' => ['sometimes', 'array', 'max:30'],
            'director.*' => ['string', 'max:255'],
            'writers' => ['sometimes', 'array', 'max:30'],
            'writers.*' => ['string', 'max:255'],
            'cast' => ['sometimes', 'array', 'max:100'],
            'cast.*' => ['string', 'max:255'],
            'imdb_rating' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'displayed_rating' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'original_language' => ['nullable', 'string', 'max:100'],
            'subtitle_language' => ['nullable', 'string', 'max:100'],
            'metadata_providers' => ['sometimes', 'array', 'max:3'],
            'metadata_providers.*' => ['string', 'in:Aflaam,MyCima,TopCinema'],
            'metadata_provenance' => ['sometimes', 'array', 'max:20'],
            'metadata_provenance.*' => ['array', 'max:3'],
            'metadata_provenance.*.*' => ['string', 'in:Aflaam,MyCima,TopCinema'],
            'quality' => ['required', 'string', 'regex:/^\d{3,4}p$/'],
            'server' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9.-]+$/'],
            'filename' => ['required', 'string', 'max:255', 'not_regex:~[\\\\/\x00-\x1F]~u'],
            'media_url' => ['required', 'string', 'url', 'max:4096'],
            'download_referer' => ['required', 'string', 'url', 'max:2048'],
            'user_agent' => ['required', 'string', 'max:1024'],
            'content_length' => ['required', 'integer', 'min:10000000', 'max:2147483648'],
            'supports_range' => ['required', 'accepted'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:128', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'cookie' => ['nullable', 'string', 'max:4096', 'not_regex:/[\r\n]/'],
            'cookie_host' => ['nullable', 'string', 'max:253'],
            'fallback_sources' => ['sometimes', 'array'],
        ]);

        $providerHosts = config('movie_imports.provider_hosts.'.$data['provider'], []);
        $this->assertAllowedUrl($data['source_url'], $providerHosts, 'source_url');

        $mediaHost = $this->assertAllowedUrl(
            $data['media_url'],
            config('movie_imports.authorized_media_hosts', []),
            'media_url',
        );
        if (isset($data['poster_url'])) {
            $this->assertAllowedUrl($data['poster_url'], self::POSTER_HOSTS, 'poster_url');
        }
        $refererHosts = [
            ...array_merge(...array_values(config('movie_imports.provider_hosts', []))),
            ...config('movie_imports.download_server_hosts', []),
            ...config('movie_imports.authorized_media_hosts', []),
        ];
        $this->assertAllowedUrl($data['download_referer'], $refererHosts, 'download_referer');

        if (isset($data['cookie']) && $data['cookie'] !== '') {
            if (($data['cookie_host'] ?? null) !== $mediaHost) {
                throw ValidationException::withMessages([
                    'cookie_host' => 'Cookies must be scoped to the media destination host.',
                ]);
            }
        } elseif (isset($data['cookie_host'])) {
            throw ValidationException::withMessages([
                'cookie_host' => 'A cookie destination is only valid when cookies are provided.',
            ]);
        }

        $fallbackSources = $data['fallback_sources'] ?? [];
        foreach ($fallbackSources as $provider => $url) {
            if (! in_array($provider, config('movie_imports.providers'), true) || ! is_string($url)) {
                throw ValidationException::withMessages(['fallback_sources' => 'Fallback provider data is invalid.']);
            }
            $this->assertAllowedUrl($url, config('movie_imports.provider_hosts.'.$provider, []), 'fallback_sources');
        }

        $userId = config('movie_imports.oracle_import_user_id');
        if (! is_numeric($userId) || ! User::query()->whereKey((int) $userId)->exists()) {
            return response()->json(['message' => 'The movie import owner is not configured.'], 503);
        }

        $displayTitle = trim($data['title']);
        if (isset($data['year']) && ! preg_match('/\b'.preg_quote((string) $data['year'], '/').'\b/u', $displayTitle)) {
            $displayTitle .= ' ('.$data['year'].')';
        }
        $sources = [$data['provider'] => $data['source_url']] + $fallbackSources;
        $sourceMetadata = array_filter([
            'external_id' => $data['external_id'],
            'original_title' => trim($data['original_title'] ?? $data['title']),
            'year' => isset($data['year']) ? (string) $data['year'] : null,
            'genres' => $data['genres'] ?? [],
            'director' => $data['director'] ?? [],
            'writers' => $data['writers'] ?? [],
            'cast' => $data['cast'] ?? [],
            'imdb_rating' => $data['imdb_rating'] ?? null,
            'displayed_rating' => $data['displayed_rating'] ?? null,
            'original_language' => $data['original_language'] ?? null,
            'subtitle_language' => $data['subtitle_language'] ?? null,
            'sources' => $sources,
            'metadata_providers' => $data['metadata_providers'] ?? [$data['provider']],
            'metadata_provenance' => $data['metadata_provenance'] ?? [],
            'selected_provider' => $data['provider'],
            'selected_quality' => $data['quality'],
            'selected_server' => $data['server'],
            'selected_filename' => $data['filename'],
        ], static fn (mixed $value): bool => $value !== null);

        try {
            [$import, $created] = DB::transaction(function () use ($data, $displayTitle, $sourceMetadata, $userId): array {
                $existing = MovieImport::query()->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return [$existing, false];
                }

                $import = MovieImport::query()->create([
                    'user_id' => (int) $userId,
                    'title' => $displayTitle,
                    'description' => trim(strip_tags((string) ($data['description'] ?? ''))),
                    'source' => $data['provider'],
                    'source_url' => $data['source_url'],
                    'poster_url' => $data['poster_url'] ?? null,
                    'source_metadata' => $sourceMetadata,
                    'idempotency_key' => $data['idempotency_key'],
                    'status' => 'queued',
                ]);

                return [$import, true];
            });
        } catch (QueryException $exception) {
            $import = MovieImport::query()->where('idempotency_key', $data['idempotency_key'])->first();
            if (! $import) {
                throw $exception;
            }
            $created = false;
        }

        if ($created) {
            ImportMovie::dispatch($import->getKey(), false, [
                'url' => $data['media_url'],
                'quality' => $data['quality'],
                'server' => $data['server'],
                'filename' => $data['filename'],
                'referer' => $data['download_referer'],
                'user_agent' => $data['user_agent'],
                'content_length' => (int) $data['content_length'],
                'supports_range' => true,
                ...((isset($data['cookie']) && $data['cookie'] !== '') ? [
                    'cookie' => $data['cookie'],
                    'cookie_host' => $mediaHost,
                ] : []),
            ])->onConnection('background');
        }

        return response()->json([
            'import_id' => $import->getKey(),
            'accepted' => true,
            'queue_status' => $import->status,
            'duplicate' => ! $created,
        ], $created ? 202 : 200)->header('Cache-Control', 'no-store, private');
    }

    /** @param list<string> $allowedHosts */
    private function assertAllowedUrl(string $value, array $allowedHosts, string $field): string
    {
        $url = parse_url($value);
        $host = strtolower((string) ($url['host'] ?? ''));
        $allowed = is_array($url)
            && strtolower((string) ($url['scheme'] ?? '')) === 'https'
            && ! isset($url['user'])
            && ! isset($url['pass'])
            && ! isset($url['port'])
            && collect($allowedHosts)->contains(fn (string $allowedHost): bool => $host === strtolower($allowedHost) || str_ends_with($host, '.'.strtolower($allowedHost))
            );

        if (! $allowed) {
            throw ValidationException::withMessages([$field => 'The URL host is not approved.']);
        }

        return $host;
    }
}
