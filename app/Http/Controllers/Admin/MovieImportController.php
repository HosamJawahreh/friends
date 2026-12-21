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
        $results = [];
        $error = null;
        $diagnosticId = null;
        $runtimeDiagnostic = [];
        $localMovies = Movie::query()->where('is_available', true)->get()
            ->filter(fn (Movie $movie): bool => $identity->matchesSearch($movie->title, $query));

        try {
            $response = $browser->run('search', $query);
            foreach ($response['results'] ?? [] as $result) {
                if (! is_array($result) || ! isset($result['title'], $result['url'], $result['site'])) {
                    continue;
                }
                if ($localMovies->contains(fn (Movie $movie): bool => $identity->normalize($movie->title) === $identity->normalize($result['title']))) {
                    continue;
                }
                $result['duplicate'] = $identity->exists($result['title']);
                $result['token'] = Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR));
                $results[] = $result;
            }
            if ($results === [] && ($response['errors'] ?? []) !== []) {
                $error = implode(' ', $response['errors']);
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            if ($exception instanceof MovieSourceBrowserException) {
                $diagnosticId = $exception->diagnosticId;
                $runtimeDiagnostic = $exception->runtimeDiagnostic;
            }
        }

        if ($error !== null) {
            $diagnosticId ??= (string) Str::uuid();
            Log::warning('Movie source search failed.', [
                'diagnostic_id' => $diagnosticId,
                'title' => $query,
                'error' => $error,
                'php_fpm_runtime' => $runtimeDiagnostic,
            ]);
        }

        return view('admin.library.movie-source-results', compact('query', 'results', 'error', 'diagnosticId', 'localMovies'));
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
            || ($site === 'EgyDead' && $host === 'tv10.egydead.live' && preg_match('/^\/(?:مشاهدة-)?فيلم[-\/]/u', urldecode(parse_url($url, PHP_URL_PATH) ?: '')));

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

        return redirect()->route('admin.library.movies.create')->with('status', 'Movie import queued. Its status appears below.');
    }
}
