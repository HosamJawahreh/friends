<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\MovieSourceBrowserException;
use App\Http\Controllers\Controller;
use App\Jobs\ImportMovie;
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
                $result['sources'] = [$result['site'] => $result['url']];
                $year = (string) ($result['year'] ?? '');
                $key = $identity->normalize($result['title']).':'.$year;
                if (isset($results[$key])) {
                    $results[$key]['sources'][$result['site']] = $result['url'];
                    foreach (['description', 'poster', 'genres', 'director', 'writers', 'cast'] as $field) {
                        if (empty($results[$key][$field]) && ! empty($result[$field])) {
                            $results[$key][$field] = $result[$field];
                        }
                    }
                } else {
                    $results[$key] = $result;
                }
            }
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
        $url = is_array($variant) ? ($variant['url'] ?? null) : null;
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
        $approvedMediaHost = collect(config('movie_imports.authorized_media_hosts', []))
            ->contains(fn (string $allowedHost): bool => $host === $allowedHost
                || (is_string($host) && str_ends_with($host, '.'.$allowedHost)));
        if (! is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null || ! $approvedMediaHost) {
            return back()->withErrors(['variant' => 'This download server is unavailable or not approved. Search again.']);
        }
        $title = trim($movie['title']);
        if ($title === '' || mb_strlen($title) > 255 || app(MovieImportIdentity::class)->exists($title)) {
            return back()->withErrors(['candidate' => 'This movie is already in the library or cannot be imported.']);
        }

        $import = MovieImport::query()->create([
            'user_id' => $request->user()->getKey(),
            'title' => $title,
            'description' => Str::limit(trim(strip_tags((string) ($movie['description'] ?? ''))), 2000, ''),
            'source' => $movie['selected_provider'] ?? array_key_first($movie['sources']),
            'source_url' => $movie['selected_source_url'] ?? $movie['sources'][$movie['selected_provider'] ?? array_key_first($movie['sources'])] ?? '',
            'poster_url' => is_string($movie['poster'] ?? null) && str_starts_with($movie['poster'], 'https://') ? $movie['poster'] : null,
            'source_metadata' => array_intersect_key($movie, array_flip([
                'original_title', 'year', 'genres', 'director', 'writers', 'cast',
                'imdb_rating', 'displayed_rating', 'original_language',
                'original_language_label', 'subtitle_language', 'subtitle_language_label', 'type', 'sources',
            ])) + [
                'selected_provider' => $movie['selected_provider'] ?? array_key_first($movie['sources']),
                'selected_source_url' => $movie['selected_source_url'] ?? $movie['sources'][$movie['selected_provider'] ?? array_key_first($movie['sources'])] ?? '',
                'selected_quality' => $variant['quality'] ?? '',
                'selected_server' => $variant['server'] ?? '',
            ],
            'status' => 'queued',
        ]);
        ImportMovie::dispatch($import->getKey())->onConnection('background');

        return redirect()->route('admin.library.movies.create')->with('status', 'Movie download queued. It will be playable after file verification.');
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
        $token = Crypt::encryptString(json_encode($movie, JSON_THROW_ON_ERROR));

        return view('admin.library.movie-selected', ['movie' => $movie, 'token' => $token]);
    }
}
