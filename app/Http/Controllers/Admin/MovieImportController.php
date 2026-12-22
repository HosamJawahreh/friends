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
    public function search(Request $request, MovieSourceBrowser $browser, MovieImportIdentity $identity, InternetArchiveMovieProvider $archive): View
    {
        $query = trim($request->validate(['title' => ['required', 'string', 'min:3', 'max:100']])['title']);
        $results = [];
        $error = null;
        $providerDiagnostics = [];
        $diagnosticId = null;
        $runtimeDiagnostic = [];
        $technicalError = null;
        $localMovies = Movie::query()->where('is_available', true)->get()
            ->filter(fn (Movie $movie): bool => $identity->matchesSearch($movie->title, $query));

        foreach (config('movie_imports.providers', []) as $provider) {
            $cacheKey = 'movie-source-blocked:'.md5($provider);
            if (Cache::has($cacheKey)) {
                $providerDiagnostics[] = ['name' => $provider, 'status' => 'ACCESS_BLOCKED', 'message' => 'Access blocked recently; paused for 30 minutes.'];

                continue;
            }

            try {
                $response = $provider === 'Internet Archive'
                    ? ['results' => $archive->search($query)]
                    : $browser->run('search', $query, $provider);
                $diagnostic = $response['providers'][0] ?? [
                    'name' => $provider,
                    'status' => ($response['results'] ?? []) === [] ? 'NO_RESULTS' : 'SUCCESS',
                ];
                $providerDiagnostics[] = $diagnostic;
                if ($diagnostic['status'] === 'ACCESS_BLOCKED') {
                    Cache::put($cacheKey, true, now()->addMinutes(30));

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
                $status = str_contains($exception->getMessage(), 'ACCESS_BLOCKED') ? 'ACCESS_BLOCKED'
                    : (preg_match('/timeout|timed out|cURL error 28/i', $exception->getMessage()) ? 'TIMEOUT' : 'PROVIDER_ERROR');
                $providerDiagnostics[] = ['name' => $provider, 'status' => $status, 'message' => $exception->getMessage()];
                if ($status === 'ACCESS_BLOCKED') {
                    Cache::put($cacheKey, true, now()->addMinutes(30));
                }
                if ($exception instanceof MovieSourceBrowserException) {
                    $diagnosticId = $exception->diagnosticId;
                    $runtimeDiagnostic = $exception->runtimeDiagnostic;
                    $technicalError = $exception->getMessage();
                }
            }
        }

        $providerStatuses = collect($providerDiagnostics)->pluck('status');
        $completedSearches = $providerStatuses->filter(fn (string $status): bool => in_array($status, ['SUCCESS', 'NO_RESULTS'], true))->count();
        $searchIncomplete = $providerStatuses->contains(fn (string $status): bool => in_array($status, ['ACCESS_BLOCKED', 'TIMEOUT', 'PROVIDER_ERROR'], true));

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

        $providerDisplayDiagnostics = collect($providerDiagnostics)
            ->map(function (array $provider): array {
                $presentation = match ($provider['status'] ?? null) {
                    'SUCCESS' => ['label' => 'Available', 'message' => 'This source responded successfully.'],
                    'NO_RESULTS' => ['label' => 'No results', 'message' => 'No matching titles were found at this source.'],
                    'ACCESS_BLOCKED' => ['label' => 'Skipped', 'message' => 'Access was denied, so this source was skipped. Search continued with available sources.'],
                    'TIMEOUT' => ['label' => 'Timed out', 'message' => 'This source took too long to respond.'],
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
            'technicalError',
        ));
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
        $host = parse_url($url ?: '', PHP_URL_HOST);
        $allowed = ($site === 'FaselHD' && preg_match('/^web\d+x\.faselhdx\.life$/', $host ?: '') && str_contains(parse_url($url, PHP_URL_PATH) ?: '', '/movies/'))
            || ($site === 'EgyDead' && $host === 'tv10.egydead.live' && preg_match('/^\/(?:مشاهدة-)?فيلم[-\/]/u', urldecode(parse_url($url, PHP_URL_PATH) ?: '')))
            || ($site === 'Internet Archive' && $host === 'archive.org' && preg_match('~^/details/[A-Za-z0-9._-]+$~', parse_url($url, PHP_URL_PATH) ?: ''));

        if (! $allowed || ! str_starts_with($url, 'https://') || $title === '' || mb_strlen($title) > 255) {
            return back()->withErrors(['candidate' => 'This movie source is invalid. Search again.']);
        }

        if ($identity->exists($title)) {
            return back()->withErrors(['candidate' => 'This movie is already in the library or import queue.']);
        }

        $import = MovieImport::query()->create([
            'user_id' => $request->user()->getKey(),
            'title' => $title,
            'source' => $site,
            'source_url' => $url,
            'poster_url' => is_string($poster) && str_starts_with($poster, 'https://') ? $poster : null,
            'status' => 'queued',
        ]);

        ImportMovie::dispatch($import->getKey())->onConnection('movie_imports')->onQueue('movie-imports');
        ImportMovie::dispatch($import->getKey())->onConnection('background');

        return redirect()->route('admin.library.movies.create')->with('status', 'Movie import queued. Its status appears below.');
    }
}
