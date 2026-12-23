<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\MovieSourceBrowserException;
use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Support\MovieImportIdentity;
use App\Support\MovieSourceBrowser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class MovieImportController extends Controller
{
    public function search(Request $request, MovieSourceBrowser $browser, MovieImportIdentity $identity): View
    {
        $query = trim($request->validate(['title' => ['required', 'string', 'min:3', 'max:100']])['title']);
        $localMovies = Movie::query()->where('is_available', true)->get()
            ->filter(fn (Movie $movie): bool => $identity->matchesSearch($movie->title, $query))
            ->each(fn (Movie $movie) => $movie->setAttribute('search_display_title', $identity->displayTitle($movie->title, $movie->filename)));
        $results = [];
        $error = null;
        $diagnosticId = null;
        $technicalError = null;
        $providerDiagnostics = [];
        $providerOrder = array_flip(config('movie_imports.providers'));

        try {
            $response = $browser->run('search', $query, implode(',', config('movie_imports.providers')));
            $providerDiagnostics = $response['providers'] ?? [];
            foreach ($response['results'] ?? [] as $result) {
                if (! is_array($result) || ! in_array($result['site'] ?? null, config('movie_imports.providers'), true)
                    || ($result['available'] ?? null) !== false || ! isset($result['title'], $result['url'])) {
                    continue;
                }
                if ($localMovies->contains(fn (Movie $movie): bool => $identity->normalize($movie->title) === $identity->normalize($result['title']))) {
                    continue;
                }
                $result['description'] = Str::limit(trim(strip_tags((string) ($result['description'] ?? ''))), 220);
                $provider = $result['site'];
                $result['sources'] = [$provider => $result['url']];
                $result['metadata_providers'] = [$provider];
                $result['metadata_provenance'] = [];
                foreach (['title', 'original_title', 'description', 'poster', 'year', 'genres', 'director', 'writers', 'cast', 'imdb_rating'] as $field) {
                    if (! empty($result[$field])) {
                        $result['metadata_provenance'][$field] = [$provider];
                    }
                }
                $year = (string) ($result['year'] ?? '');
                $key = $identity->normalize($result['title']).':'.$year;
                if (isset($results[$key])) {
                    $results[$key]['candidates'][] = $result;
                } else {
                    $results[$key] = ['candidates' => [$result]];
                }
            }
            foreach ($results as &$group) {
                $candidates = $group['candidates'];
                usort($candidates, fn (array $left, array $right): int => ($providerOrder[$left['site']] ?? PHP_INT_MAX)
                    <=> ($providerOrder[$right['site']] ?? PHP_INT_MAX));
                $primary = $candidates[0];
                $primary['sources'] = [];
                $primary['metadata_providers'] = [];
                $primary['metadata_provenance'] = [
                    'title' => [$primary['site']],
                    'original_title' => [$primary['site']],
                ];

                foreach ($candidates as $candidate) {
                    $candidateProvider = $candidate['site'];
                    $primary['sources'][$candidateProvider] = $candidate['url'];
                    $primary['metadata_providers'][] = $candidateProvider;
                }
                $primary['metadata_providers'] = array_values(array_unique($primary['metadata_providers']));
                foreach (['description', 'poster', 'year', 'imdb_rating'] as $field) {
                    foreach ($candidates as $candidate) {
                        if (! empty($candidate[$field])) {
                            $primary[$field] = $candidate[$field];
                            $primary['metadata_provenance'][$field] = [$candidate['site']];

                            break;
                        }
                    }
                }
                foreach (['genres', 'director', 'writers', 'cast'] as $field) {
                    $values = [];
                    $provenance = [];
                    foreach ($candidates as $candidate) {
                        $candidateValues = is_array($candidate[$field] ?? null) ? $candidate[$field] : [];
                        if ($candidateValues === []) {
                            continue;
                        }
                        $provenance[] = $candidate['site'];
                        foreach ($candidateValues as $value) {
                            if (is_string($value) && trim($value) !== '' && ! in_array($value, $values, true)) {
                                $values[] = $value;
                            }
                        }
                    }
                    if ($values !== []) {
                        $primary[$field] = $values;
                        $primary['metadata_provenance'][$field] = array_values(array_unique($provenance));
                    }
                }
                $primary['site'] = array_key_first($primary['sources']);
                $primary['download_provider'] = $primary['site'];
                $primary['download_source_url'] = $primary['sources'][$primary['site']];
                $group = $primary;
            }
            unset($group);
            $results = array_values($results);
            foreach ($results as &$result) {
                $result['token'] = Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR));
            }
            unset($result);
        } catch (Throwable $exception) {
            $technicalError = $exception->getMessage();
            $diagnosticId = $exception instanceof MovieSourceBrowserException ? $exception->diagnosticId : (string) Str::uuid();
            $providerDiagnostics = array_map(
                fn (string $name): array => [
                    'name' => $name,
                    'status' => $exception instanceof MovieSourceBrowserException ? $exception->status : 'PROVIDER_ERROR',
                ],
                config('movie_imports.providers'),
            );
            $error = str_contains($technicalError, 'MOVIE_SOURCE_CDP_URL')
                ? 'Movie search is not connected to the Oracle browser service. Configure MOVIE_SOURCE_CDP_URL on the application server.'
                : 'Movie metadata is temporarily unavailable. Try again later.';
            Log::warning('Movie metadata search failed.', ['diagnostic_id' => $diagnosticId, 'error' => $technicalError]);
        }

        $successfulProviderStatuses = ['SUCCESS', 'NO_RESULTS', 'MATCH_FOUND', 'NO_MATCH', 'NO_RESULTS_RETURNED'];
        $searchIncomplete = collect($providerDiagnostics)->contains(fn (array $provider): bool => ! in_array($provider['status'] ?? '', $successfulProviderStatuses, true));
        if ($searchIncomplete && $results === [] && $localMovies->isEmpty()) {
            $error ??= 'Movie metadata is temporarily unavailable. Try again later.';
            $diagnosticId ??= (string) Str::uuid();
            $providerErrors = collect($providerDiagnostics)
                ->filter(fn (array $provider): bool => ! in_array($provider['status'] ?? '', $successfulProviderStatuses, true))
                ->map(fn (array $provider): string => (string) ($provider['name'] ?? 'Movie source').': '
                    .(string) ($provider['message'] ?? $provider['status'] ?? 'Provider request failed.'))
                ->values();
            $technicalError ??= $providerErrors->implode(' | ') ?: 'Movie source providers returned no results.';
            Log::warning('Movie metadata providers were unavailable.', [
                'diagnostic_id' => $diagnosticId,
                'provider_errors' => $providerErrors->all(),
            ]);
        }
        $providerDisplayDiagnostics = collect($providerDiagnostics)->map(static function (array $provider): array {
            $status = (string) ($provider['status'] ?? 'UNKNOWN');

            return [
                'name' => (string) ($provider['name'] ?? 'Movie source'),
                'status' => $status,
                'label' => match ($status) {
                    'SUCCESS', 'MATCH_FOUND' => 'Metadata available',
                    'NO_RESULTS', 'NO_RESULTS_RETURNED' => 'No results returned',
                    'NO_MATCH' => 'No matching title/year',
                    default => 'Unavailable',
                },
                'message' => match ($status) {
                    'SUCCESS', 'MATCH_FOUND' => 'Matching movie details were found. Video availability is unverified.',
                    'NO_RESULTS', 'NO_RESULTS_RETURNED' => (string) ($provider['name'] ?? 'Movie source').' returned no movie result cards for this search.',
                    'NO_MATCH' => (string) ($provider['name'] ?? 'Movie source').' returned movie cards, but none matched the requested title and release year.',
                    default => 'Movie details could not be checked. You can retry now.',
                },
            ];
        })->all();

        $imports = MovieImport::query()->visibleInRecentDownloads()->latest()->get();
        $metadataNotice = null;

        return view('admin.library.movie-source-results', compact(
            'query', 'results', 'error', 'diagnosticId', 'localMovies',
            'providerDisplayDiagnostics', 'searchIncomplete', 'technicalError',
            'imports', 'metadataNotice',
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'candidate' => ['required', 'string', 'max:10000'],
            'variant' => ['required', 'integer', 'min:0', 'max:20'],
        ]);
        try {
            $movie = json_decode(Crypt::decryptString($data['candidate']), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return back()->withErrors(['candidate' => 'This movie preview has expired. Search again.']);
        }
        if (! is_array($movie) || ! is_string($movie['title'] ?? null)
            || ! is_array($movie['sources'] ?? null)
            || ! is_array($movie['download_variants'] ?? null)) {
            return back()->withErrors(['candidate' => 'This movie preview is invalid. Search again.']);
        }
        $variant = $movie['download_variants'][(int) $data['variant']] ?? null;
        if (! is_array($variant) || ! is_string($variant['quality'] ?? null)
            || preg_match('/^\d{3,4}p$/', $variant['quality']) !== 1) {
            return back()->withErrors(['variant' => 'This download choice has expired. Select the movie again.']);
        }
        $title = trim($movie['title']);
        if ($title === '' || mb_strlen($title) > 255 || app(MovieImportIdentity::class)->exists($title)) {
            return back()->withErrors(['candidate' => 'This movie is already in the library or cannot be imported.']);
        }

        $requestPayload = [
            'title' => $title,
            'original_title' => $movie['original_title'] ?? $title,
            'external_id' => $movie['external_id'] ?? $movie['post_id'] ?? null,
            'year' => $movie['year'] ?? null,
            'description' => Str::limit(trim(strip_tags((string) ($movie['description'] ?? ''))), 2000, ''),
            'poster' => $movie['poster'] ?? null,
            'genres' => $movie['genres'] ?? [],
            'director' => $movie['director'] ?? [],
            'writers' => $movie['writers'] ?? [],
            'cast' => $movie['cast'] ?? [],
            'imdb_rating' => $movie['imdb_rating'] ?? null,
            'displayed_rating' => $movie['displayed_rating'] ?? null,
            'original_language' => $movie['original_language'] ?? null,
            'subtitle_language' => $movie['subtitle_language'] ?? null,
            'metadata_providers' => $movie['metadata_providers'] ?? array_keys($movie['sources']),
            'metadata_provenance' => $movie['metadata_provenance'] ?? [],
            'sources' => $movie['sources'],
            'preferred_quality' => $variant['quality'],
            'idempotency_key' => $movie['idempotency_key'] ?? (string) Str::uuid(),
        ];

        try {
            $acknowledgement = app(MovieSourceBrowser::class)->run(
                'handoff',
                json_encode($requestPayload, JSON_THROW_ON_ERROR),
            );
        } catch (Throwable $exception) {
            $diagnosticId = $exception instanceof MovieSourceBrowserException ? $exception->diagnosticId : (string) Str::uuid();
            Log::warning('Oracle movie import handoff failed.', [
                'diagnostic_id' => $diagnosticId,
                'provider_priority' => config('movie_imports.providers'),
                'failure' => $exception instanceof MovieSourceBrowserException ? $exception->status : 'HANDOFF_ERROR',
                'reason' => Str::limit($exception->getMessage(), 500),
            ]);

            return back()->withErrors([
                'variant' => 'The selected movie could not be handed to the import service. Try selecting it again. Diagnostic reference: '.$diagnosticId,
            ]);
        }

        if (($acknowledgement['accepted'] ?? false) !== true || ! isset($acknowledgement['import_id'])) {
            return back()->withErrors(['variant' => 'The import service did not acknowledge this movie. Select it again to retry.']);
        }

        return redirect()->route('admin.library.movies.create')->with('status', 'Movie import accepted. It will be playable after the downloaded file is verified.');
    }

    public function select(Request $request, MovieSourceBrowser $browser): View|RedirectResponse
    {
        $token = $request->validate(['candidate' => ['required', 'string', 'max:10000']])['candidate'];
        try {
            $movie = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return back()->withErrors(['candidate' => 'This movie preview has expired. Search again.']);
        }
        if (! is_array($movie) || ! isset($movie['title'], $movie['sources'])
            || ! is_array($movie['sources'])
            || array_diff(array_keys($movie['sources']), config('movie_imports.providers')) !== []) {
            return back()->withErrors(['candidate' => 'This movie preview is invalid. Search again.']);
        }

        try {
            $movie['download_variants'] = [];
            $resolutionErrors = [];
            foreach (config('movie_imports.providers') as $provider) {
                $sourceUrl = $movie['sources'][$provider] ?? null;
                if (! is_string($sourceUrl)) {
                    continue;
                }
                try {
                    $downloads = $browser->run('resolve', $sourceUrl, $provider);
                } catch (Throwable $exception) {
                    $resolutionErrors[] = $provider;
                    Log::warning('Movie provider download lookup failed.', [
                        'provider' => $provider,
                        'error' => $exception->getMessage(),
                    ]);

                    continue;
                }
                $variants = array_values(array_filter($downloads['variants'] ?? [],
                    fn (mixed $variant): bool => is_array($variant) && is_string($variant['url'] ?? null)
                        && str_starts_with($variant['url'], 'https://')));
                if ($variants !== []) {
                    $movie['selected_provider'] = $provider;
                    $movie['selected_source_url'] = $sourceUrl;
                    $movie['download_variants'] = $variants;
                    $movie['resolution_errors'] = $resolutionErrors;
                    Log::info('Movie provider returned a validated media response.', [
                        'provider' => $provider,
                        'status' => 'VALID_DOWNLOAD_FOUND',
                        'quality' => $variants[0]['quality'] ?? 'Quality not stated',
                        'server' => $variants[0]['server'] ?? 'Unknown server',
                    ]);
                    break;
                }
                $resolutionErrors[] = $provider;
                Log::notice('Movie provider did not resolve a valid media response.', [
                    'provider' => $provider,
                    'status' => 'RESOLUTION_FAILED',
                    'failure_reason' => 'The provider returned no validated media response.',
                ]);
            }
            $movie['resolution_errors'] = $resolutionErrors;
        } catch (Throwable $exception) {
            $movie['download_variants'] = [];
            Log::warning('TopCinema download-server lookup failed.', ['error' => $exception->getMessage()]);
        }
        $movie['idempotency_key'] = (string) Str::uuid();
        $token = Crypt::encryptString(json_encode($movie, JSON_THROW_ON_ERROR));

        return view('admin.library.movie-selected', ['movie' => $movie, 'token' => $token]);
    }
}
