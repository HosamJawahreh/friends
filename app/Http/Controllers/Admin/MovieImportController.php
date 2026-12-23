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
            $response = $browser->run('search', $query, 'TopCinema,Shoof Aflam');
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

        $searchIncomplete = collect($providerDiagnostics)->contains(fn (array $provider): bool => ! in_array($provider['status'] ?? '', ['SUCCESS', 'NO_RESULTS'], true));
        if ($searchIncomplete && $results === [] && $localMovies->isEmpty()) {
            $error ??= 'Movie metadata is temporarily unavailable. Try again later.';
            $diagnosticId ??= (string) Str::uuid();
        }
        $providerDisplayDiagnostics = collect($providerDiagnostics)->map(static function (array $provider): array {
            $status = (string) ($provider['status'] ?? 'UNKNOWN');

            return [
                'name' => (string) ($provider['name'] ?? 'Movie source'),
                'status' => $status,
                'label' => match ($status) {
                    'SUCCESS' => 'Metadata available',
                    'NO_RESULTS' => 'No results',
                    default => 'Unavailable',
                },
                'message' => match ($status) {
                    'SUCCESS' => 'Movie details were found. Video availability is unverified.',
                    'NO_RESULTS' => 'No matching movie details were found.',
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
            'media_url' => ['required', 'url', 'max:2000'],
            'rights_confirmed' => ['accepted'],
        ]);
        try {
            $movie = json_decode(Crypt::decryptString($data['candidate']), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return back()->withErrors(['candidate' => 'This movie preview has expired. Search again.']);
        }
        if (! is_array($movie) || ! is_string($movie['title'] ?? null)
            || ! is_array($movie['sources'] ?? null)) {
            return back()->withErrors(['candidate' => 'This movie preview is invalid. Search again.']);
        }
        $url = $data['media_url'];
        $host = parse_url($url, PHP_URL_HOST);
        $path = parse_url($url, PHP_URL_PATH);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null
            || ! in_array($host, config('movie_imports.authorized_media_hosts'), true)
            || ! is_string($path) || ! preg_match('/\.mp4$/i', $path)) {
            return back()->withErrors(['media_url' => 'Use an HTTPS MP4 URL from an approved media host.']);
        }
        $title = trim($movie['title']);
        if ($title === '' || mb_strlen($title) > 255 || app(MovieImportIdentity::class)->exists($title)) {
            return back()->withErrors(['candidate' => 'This movie is already in the library or cannot be imported.']);
        }

        $import = MovieImport::query()->create([
            'user_id' => $request->user()->getKey(),
            'title' => $title,
            'description' => Str::limit(trim(strip_tags((string) ($movie['description'] ?? ''))), 2000, ''),
            'source' => 'Authorized Media',
            'source_url' => $url,
            'poster_url' => is_string($movie['poster'] ?? null) && str_starts_with($movie['poster'], 'https://') ? $movie['poster'] : null,
            'source_metadata' => array_intersect_key($movie, array_flip([
                'original_title', 'year', 'genres', 'director', 'writers', 'cast',
                'imdb_rating', 'displayed_rating', 'sources',
            ])),
            'status' => 'queued',
        ]);
        ImportMovie::dispatch($import->getKey())->onConnection('background');

        return redirect()->route('admin.library.movies.create')->with('status', 'Movie download queued. It will be playable after file verification.');
    }

    public function select(Request $request): View|RedirectResponse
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

        return view('admin.library.movie-selected', ['movie' => $movie, 'token' => $token]);
    }
}
