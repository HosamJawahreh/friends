<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\MovieSourceBrowserException;
use App\Http\Controllers\Controller;
use App\Jobs\ImportMovie;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Support\InternetArchiveMovieProvider;
use App\Support\MovieImportIdentity;
use App\Support\MovieSourceBrowser;
use App\Support\WikipediaMovieCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class MovieImportController extends Controller
{
    public function search(Request $request, MovieSourceBrowser $browser, MovieImportIdentity $identity, InternetArchiveMovieProvider $archive, WikipediaMovieCatalog $catalog): View
    {
        $query = trim($request->validate(['title' => ['required', 'string', 'min:3', 'max:100']])['title']);
        $retryTimedOutProviders = $request->boolean('retry_timeouts');
        $retryBlockedProviders = $request->boolean('retry_blocked');
        $results = [];
        $error = null;
        $providerDiagnostics = [];
        $diagnosticId = null;
        $runtimeDiagnostic = [];
        $technicalError = null;
        $localMovies = Movie::query()->where('is_available', true)->get()
            ->filter(fn (Movie $movie): bool => $identity->matchesSearch($movie->title, $query))
            ->each(fn (Movie $movie) => $movie->setAttribute('search_display_title', $identity->displayTitle($movie->title, $movie->filename)));

        $metadataNotice = null;
        $catalogMovies = [];
        if (config('movie_imports.catalog_enabled', true)) {
            try {
                $catalogMovies = $catalog->search($query);
            } catch (Throwable $exception) {
                $metadataNotice = 'Film details could not be checked right now.';
                Log::warning('Movie metadata lookup failed.', ['title' => $query, 'error' => $exception->getMessage()]);
            }
        }
        $sourceSearchQuery = count($catalogMovies) === 1 ? $catalogMovies[0]['title'] : $query;
        $verificationTitles = array_values(array_map(
            static fn (array $movie): string => $movie['title'],
            $catalogMovies,
        ));

        $providers = config('movie_imports.providers', []);
        $pausedProviders = [];
        $browserProviders = [];
        foreach ($providers as $provider) {
            $cacheKey = 'movie-source-blocked:'.md5($provider);
            $pausedStatus = Cache::get($cacheKey);
            if ($retryTimedOutProviders && $pausedStatus === 'TIMEOUT') {
                Cache::forget($cacheKey);
                $pausedStatus = null;
            }
            if ($retryBlockedProviders && ($pausedStatus === 'ACCESS_BLOCKED' || $pausedStatus === true)) {
                Cache::forget($cacheKey);
                $pausedStatus = null;
            }
            if (in_array($pausedStatus, ['ACCESS_BLOCKED', 'TIMEOUT'], true) || $pausedStatus === true) {
                $pausedProviders[$provider] = $pausedStatus === 'TIMEOUT' ? 'TIMEOUT' : 'ACCESS_BLOCKED';
            } elseif ($provider !== 'Internet Archive') {
                $browserProviders[] = $provider;
            }
        }

        $browserResponse = [];
        $browserException = null;
        if ($browserProviders !== []) {
            $browserProviderArgument = count($browserProviders) === 1
                ? $browserProviders[0]
                : implode(',', $browserProviders);
            try {
                $browserResponse = $verificationTitles === []
                    ? $browser->run('search', $query, $browserProviderArgument)
                    : $browser->run('search', $query, $browserProviderArgument, $verificationTitles);
            } catch (Throwable $exception) {
                $browserException = $exception;
            }
        }

        foreach ($providers as $provider) {
            $cacheKey = 'movie-source-blocked:'.md5($provider);
            if (isset($pausedProviders[$provider])) {
                $status = $pausedProviders[$provider];
                $providerDiagnostics[] = [
                    'name' => $provider,
                    'status' => $status,
                    'paused' => true,
                    'message' => $status === 'TIMEOUT' ? 'Timed out recently; paused for 5 minutes.' : 'Access denied recently; paused for 30 minutes.',
                ];

                continue;
            }

            try {
                if ($provider === 'Internet Archive') {
                    $response = ['results' => $archive->search($sourceSearchQuery)];
                } else {
                    if ($browserException !== null) {
                        throw $browserException;
                    }

                    $browserResults = $browserResponse['results'] ?? [];
                    $browserProviderDiagnostics = $browserResponse['providers'] ?? [];
                    $providerResults = is_array($browserResults)
                        ? array_values(array_filter(
                            $browserResults,
                            fn (mixed $result): bool => is_array($result) && ($result['site'] ?? null) === $provider,
                        ))
                        : [];
                    $providerDiagnostic = is_array($browserProviderDiagnostics)
                        ? collect($browserProviderDiagnostics)->first(
                            fn (mixed $diagnostic): bool => is_array($diagnostic) && ($diagnostic['name'] ?? null) === $provider,
                        )
                        : null;
                    $response = [
                        'results' => $providerResults,
                        'providers' => is_array($providerDiagnostic) ? [$providerDiagnostic] : [],
                    ];
                }
                $diagnostic = $response['providers'][0] ?? [
                    'name' => $provider,
                    'status' => ($response['results'] ?? []) === [] ? 'NO_RESULTS' : 'SUCCESS',
                ];
                $providerDiagnostics[] = $diagnostic;
                if ($diagnostic['status'] === 'ACCESS_BLOCKED') {
                    Cache::put($cacheKey, 'ACCESS_BLOCKED', now()->addMinutes(30));

                    continue;
                }
                if ($diagnostic['status'] === 'TIMEOUT') {
                    Cache::put($cacheKey, 'TIMEOUT', now()->addMinutes(5));

                    continue;
                }
                foreach ($response['results'] ?? [] as $result) {
                    if (! is_array($result) || ! isset($result['title'], $result['url'], $result['site'])) {
                        continue;
                    }
                    $description = $result['description'] ?? '';
                    $result['description'] = is_string($description)
                        ? Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags($description))), 220)
                        : '';
                    if ($localMovies->contains(fn (Movie $movie): bool => $identity->normalize($movie->title) === $identity->normalize($result['title']))) {
                        continue;
                    }
                    $result['duplicate'] = $identity->exists($result['title']);
                    $result['token'] = Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR));
                    $results[] = $result;
                }
            } catch (Throwable $exception) {
                $status = $exception instanceof MovieSourceBrowserException
                    ? $exception->status
                    : (str_contains($exception->getMessage(), 'ACCESS_BLOCKED') ? 'ACCESS_BLOCKED'
                        : (preg_match('/timeout|timed out|cURL error 28/i', $exception->getMessage()) ? 'TIMEOUT' : 'PROVIDER_ERROR'));
                $providerDiagnostics[] = ['name' => $provider, 'status' => $status, 'message' => $exception->getMessage()];
                if (in_array($status, ['ACCESS_BLOCKED', 'TIMEOUT'], true)) {
                    Cache::put($cacheKey, $status, now()->addMinutes($status === 'ACCESS_BLOCKED' ? 30 : 5));
                }
                if ($exception instanceof MovieSourceBrowserException) {
                    $diagnosticId = $exception->diagnosticId;
                    $runtimeDiagnostic = $exception->runtimeDiagnostic;
                    $technicalError = $exception->getMessage();
                }
            }
        }

        foreach ($localMovies as $movie) {
            $match = $this->catalogMatch($catalogMovies, $movie->search_display_title, $identity);
            if ($match !== null) {
                $movie->setAttribute('search_display_title', $match['title']);
                $movie->setAttribute('search_description', $movie->description ?: $match['description']);
                $movie->setAttribute('search_poster', $match['poster']);
                $movie->setAttribute('search_details_url', $match['details_url']);
            }
        }

        foreach ($results as &$result) {
            $match = $this->catalogMatch($catalogMovies, $result['title'], $identity);
            if ($match !== null) {
                $result['title'] = $match['title'];
                $result['description'] = $match['description'];
                $result['poster'] = $match['poster'];
                $result['details_url'] = $match['details_url'];
                $result['token'] = Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR));
            }
        }
        unset($result);

        foreach ($catalogMovies as $movieDetails) {
            $listed = $localMovies->contains(fn (Movie $movie): bool => $this->sameFilm($movie->search_display_title, $movieDetails['title'], $identity))
                || collect($results)->contains(fn (array $result): bool => $this->sameFilm($result['title'], $movieDetails['title'], $identity));
            if (! $listed) {
                $results[] = [
                    'site' => 'Wikipedia', 'title' => $movieDetails['title'],
                    'description' => $movieDetails['description'], 'poster' => $movieDetails['poster'],
                    'details_url' => $movieDetails['details_url'], 'available' => false,
                    'duplicate' => $identity->exists($movieDetails['title']),
                ];
            }
        }

        $providerStatuses = collect($providerDiagnostics)->pluck('status');
        $completedSearches = $providerStatuses->filter(fn (string $status): bool => in_array($status, ['SUCCESS', 'NO_RESULTS'], true))->count();
        $searchIncomplete = $providerStatuses->contains(fn (string $status): bool => in_array($status, ['ACCESS_BLOCKED', 'TIMEOUT', 'PROVIDER_ERROR', 'INFRASTRUCTURE_ERROR'], true));
        $canRetryTimedOutProviders = $providerStatuses->contains('TIMEOUT');
        $canRetryBlockedProviders = $providerStatuses->contains('ACCESS_BLOCKED');

        if ($results === [] && $localMovies->isEmpty() && $completedSearches === 0) {
            $error = $providerDiagnostics === []
                ? 'No movie sources are available for this search. You can add the movie manually from Movie Studio.'
                : 'We could not reach any movie sources. Try again later, or add the movie manually from Movie Studio.';
        }

        if ($error !== null) {
            $diagnosticId ??= (string) Str::uuid();
            Log::warning('Movie source search failed.', [
                'diagnostic_id' => $diagnosticId,
                'title' => $query,
                'error' => $technicalError ?? $error,
                'user_message' => $error,
                'php_fpm_runtime' => $runtimeDiagnostic,
            ]);
        }

        Log::info('Movie source search provider statuses.', [
            'title' => $query,
            'providers' => $providerDiagnostics,
            'result_count' => count($results),
        ]);

        $imports = MovieImport::query()->visibleInRecentDownloads()->latest()->get();
        $providerDisplayDiagnostics = collect($providerDiagnostics)
            ->map(function (array $provider): array {
                $presentation = match ($provider['status'] ?? null) {
                    'SUCCESS' => ['label' => 'Available', 'message' => 'This source responded successfully.'],
                    'NO_RESULTS' => ['label' => 'No results', 'message' => 'No matching titles were found at this source.'],
                    'ACCESS_BLOCKED' => [
                        'label' => 'Access denied',
                        'message' => ($provider['paused'] ?? false)
                            ? 'This source is paused after an earlier access denial. Retry it to check again now.'
                            : 'This source denied access on this search. It is paused for 30 minutes; other sources were checked.',
                    ],
                    'TIMEOUT' => ['label' => 'Timed out', 'message' => str_contains((string) ($provider['message'] ?? ''), 'paused')
                        ? 'This source timed out recently and is paused for 5 minutes.'
                        : 'This source took too long to respond. Other sources were checked.'],
                    'INFRASTRUCTURE_ERROR' => ['label' => 'Temporarily unavailable', 'message' => 'The browser service is temporarily unavailable. This source was not marked as blocked.'],
                    'PROVIDER_ERROR' => ['label' => 'Unavailable', 'message' => 'This source could not complete the search.'],
                    default => ['label' => 'Status unknown', 'message' => 'The source status could not be confirmed.'],
                };

                return [
                    'name' => (string) ($provider['name'] ?? 'Movie source'),
                    'status' => (string) ($provider['status'] ?? 'UNKNOWN'),
                    ...$presentation,
                ];
            })
            ->all();

        return view('admin.library.movie-source-results', compact(
            'query',
            'results',
            'error',
            'diagnosticId',
            'localMovies',
            'providerDisplayDiagnostics',
            'searchIncomplete',
            'canRetryTimedOutProviders',
            'canRetryBlockedProviders',
            'technicalError',
            'imports',
            'metadataNotice',
        ));
    }

    /** @param array<int, array<string, mixed>> $catalogMovies
     * @return array<string, mixed>|null
     */
    private function catalogMatch(array $catalogMovies, string $title, MovieImportIdentity $identity): ?array
    {
        $matches = array_values(array_filter($catalogMovies,
            fn (array $movie): bool => $identity->normalize($movie['title']) === $identity->normalize($title)));
        $year = preg_match('/\b((?:19|20)\d{2})\b/u', $title, $parts) ? $parts[1] : null;
        if ($year !== null) {
            $matches = array_values(array_filter($matches, fn (array $movie): bool => $movie['year'] === $year));
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function sameFilm(string $left, string $right, MovieImportIdentity $identity): bool
    {
        if ($identity->normalize($left) !== $identity->normalize($right)) {
            return false;
        }
        $leftYear = preg_match('/\b((?:19|20)\d{2})\b/u', $left, $leftParts) ? $leftParts[1] : null;
        $rightYear = preg_match('/\b((?:19|20)\d{2})\b/u', $right, $rightParts) ? $rightParts[1] : null;

        return $leftYear === null || $rightYear === null || $leftYear === $rightYear;
    }

    public function store(Request $request, MovieImportIdentity $identity): RedirectResponse
    {
        $token = $request->validate(['candidate' => ['required', 'string', 'max:5000']])['candidate'];

        try {
            $candidate = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return back()->withErrors(['candidate' => 'This movie preview has expired. Search again.']);
        }

        $site = $candidate['site'] ?? null;
        $url = $candidate['url'] ?? null;
        $title = trim($candidate['title'] ?? '');
        $poster = $candidate['poster'] ?? null;
        $description = $candidate['description'] ?? null;
        $host = parse_url($url ?: '', PHP_URL_HOST);
        $allowed = ($site === 'FaselHD' && preg_match('/^(?:www\.faselhd\.cc|web\d+x\.faselhdx\.life)$/', $host ?: '') && str_starts_with(parse_url($url, PHP_URL_PATH) ?: '', '/movies/'))
            || ($site === 'EgyDead' && $host === 'tv10.egydead.live' && preg_match('/^\/(?:مشاهدة-)?فيلم[-\/]/u', urldecode(parse_url($url, PHP_URL_PATH) ?: '')))
            || ($site === 'Internet Archive' && $host === 'archive.org' && (
                preg_match('~^/details/[A-Za-z0-9._-]+$~', parse_url($url, PHP_URL_PATH) ?: '')
                || preg_match('~^/download/[A-Za-z0-9._-]+/[^/]+$~', parse_url($url, PHP_URL_PATH) ?: '')
            ));

        if (! $allowed || ! str_starts_with($url, 'https://') || $title === '' || mb_strlen($title) > 255) {
            return back()->withErrors(['candidate' => 'This movie source is invalid. Search again.']);
        }

        if ($identity->exists($title)) {
            return back()->withErrors(['candidate' => 'This movie is already in the library or import queue.']);
        }

        $import = MovieImport::query()->create([
            'user_id' => $request->user()->getKey(),
            'title' => $title,
            'description' => is_string($description) ? Str::limit(trim(strip_tags($description)), 2000, '') : null,
            'source' => $site,
            'source_url' => $url,
            'poster_url' => is_string($poster) && str_starts_with($poster, 'https://') ? $poster : null,
            'status' => 'queued',
        ]);

        ImportMovie::dispatch($import->getKey())->onConnection('background');

        return redirect()->route('admin.library.movies.create')->with('status', 'Direct download is starting. Its progress appears below.');
    }
}
