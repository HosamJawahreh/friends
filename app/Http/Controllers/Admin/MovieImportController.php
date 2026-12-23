<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\MovieSourceTask;
use App\Support\MovieImportIdentity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MovieImportController extends Controller
{
    public function search(Request $request, MovieImportIdentity $identity): View|RedirectResponse|Response
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:100'],
            'task_id' => ['nullable', 'uuid'],
        ]);
        $query = trim($data['title']);

        if (isset($data['task_id'])) {
            $task = MovieSourceTask::query()->where('task_id', $data['task_id'])
                ->where('user_id', $request->user()->getKey())->where('operation', 'search')->firstOrFail();
            $query = (string) ($task->request_payload['query'] ?? $query);

            if (in_array($task->status, ['queued', 'running'], true)) {
                return view('admin.library.movie-source-pending', [
                    'task' => $task,
                    'query' => $query,
                    'statusUrl' => route('admin.library.movies.source-tasks.show', $task->task_id),
                    'searchUrl' => route('admin.library.movies.create'),
                    'successUrl' => route('admin.library.movies.source-search', ['title' => $query, 'task_id' => $task->task_id]),
                ]);
            }

            return $this->searchResults($task, $query, $identity);
        }

        $lock = Cache::lock('movie-source:task-create', 10);
        if (! $lock->get()) {
            return response()->view('admin.library.movie-search-busy', [
                'message' => 'A movie search is already being prepared. Please try again shortly.',
            ], 409);
        }

        try {
            $activeSearch = MovieSourceTask::query()->where('operation', 'search')
                ->where(function ($query): void {
                    $query->where('status', 'queued')
                        ->orWhere(fn ($running): mixed => $running->where('status', 'running')
                            ->where('lease_expires_at', '>', now()));
                })->exists();
            if ($activeSearch) {
                return response()->view('admin.library.movie-search-busy', [
                    'message' => 'A movie search is already running. Wait for it to finish, then search again.',
                ], 409)->header('Cache-Control', 'no-store, private');
            }

            $task = MovieSourceTask::query()->create([
                'task_id' => (string) Str::uuid(),
                'user_id' => $request->user()->getKey(),
                'operation' => 'search',
                'status' => 'queued',
                'request_payload' => ['query' => $query],
            ]);
        } finally {
            $lock->release();
        }

        return redirect()->route('admin.library.movies.source-search', [
            'title' => $query,
            'task_id' => $task->task_id,
        ]);
    }

    public function select(Request $request): View|RedirectResponse
    {
        $token = $request->validate(['candidate' => ['required', 'string', 'max:20000']])['candidate'];
        try {
            $movie = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return back()->withErrors(['candidate' => 'This movie preview has expired. Search again.']);
        }

        if (! is_array($movie) || ($movie['provider'] ?? null) !== 'Aflaam'
            || ! is_string($movie['title'] ?? null) || ! is_string($movie['source_url'] ?? null)
            || ! is_array($movie['quality_options'] ?? null)) {
            return back()->withErrors(['candidate' => 'This Aflaam movie preview is invalid. Search again.']);
        }

        $movie['idempotency_key'] = (string) Str::uuid();
        $token = Crypt::encryptString(json_encode($movie, JSON_THROW_ON_ERROR));

        return view('admin.library.movie-selected', ['movie' => $movie, 'token' => $token]);
    }

    public function store(Request $request, MovieImportIdentity $identity): View|RedirectResponse
    {
        $data = $request->validate([
            'candidate' => ['required', 'string', 'max:20000'],
            'variant' => ['required', 'integer', 'min:0', 'max:20'],
        ]);

        try {
            $movie = json_decode(Crypt::decryptString($data['candidate']), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return back()->withErrors(['candidate' => 'This movie preview has expired. Search again.']);
        }

        $variant = is_array($movie['quality_options'] ?? null)
            ? ($movie['quality_options'][(int) $data['variant']] ?? null)
            : null;
        if (! is_array($movie) || ($movie['provider'] ?? null) !== 'Aflaam'
            || ! is_string($movie['title'] ?? null) || ! is_string($movie['source_url'] ?? null)
            || ! is_array($variant) || ! is_string($variant['quality'] ?? null)
            || preg_match('/^\d{3,4}p$/', $variant['quality']) !== 1
            || ! is_string($variant['download_page_url'] ?? null)) {
            return back()->withErrors(['variant' => 'This download choice has expired. Select the movie again.']);
        }

        $title = trim($movie['title']);
        if ($title === '' || mb_strlen($title) > 255 || $identity->exists($title)) {
            return back()->withErrors(['candidate' => 'This movie is already in the library or cannot be imported.']);
        }

        $task = MovieSourceTask::query()->create([
            'task_id' => (string) Str::uuid(),
            'user_id' => $request->user()->getKey(),
            'operation' => 'resolve',
            'status' => 'queued',
            'request_payload' => [
                'provider' => 'Aflaam',
                'external_id' => (string) ($movie['external_id'] ?? ''),
                'source_url' => $movie['source_url'],
                'title' => $title,
                'original_title' => (string) ($movie['original_title'] ?? $title),
                'year' => $movie['year'] ?? null,
                'description' => Str::limit(trim(strip_tags((string) ($movie['description'] ?? ''))), 2000, ''),
                'poster_url' => $movie['poster_url'] ?? null,
                'genres' => $movie['genres'] ?? [],
                'director' => $movie['director'] ?? [],
                'writers' => $movie['writers'] ?? [],
                'cast' => $movie['cast'] ?? [],
                'imdb_rating' => $movie['imdb_rating'] ?? null,
                'original_language' => $movie['original_language'] ?? null,
                'subtitle_languages' => $movie['subtitle_languages'] ?? [],
                'preferred_quality' => $variant['quality'],
                'idempotency_key' => (string) ($movie['idempotency_key'] ?? Str::uuid()),
            ],
        ]);

        return view('admin.library.movie-source-pending', [
            'task' => $task,
            'query' => $title,
            'statusUrl' => route('admin.library.movies.source-tasks.show', $task->task_id),
            'searchUrl' => route('admin.library.movies.create'),
            'successUrl' => route('admin.library.movies.create'),
        ]);
    }

    private function searchResults(MovieSourceTask $task, string $query, MovieImportIdentity $identity): View
    {
        $resultPayload = is_array($task->result_payload) ? $task->result_payload : [];
        $error = $task->status === 'failed'
            ? ($task->error_message ?: 'Aflaam search is temporarily unavailable. Try again later.')
            : null;
        $diagnosticId = $task->error_code ? $task->task_id : null;
        $technicalError = null;
        $localMovies = Movie::query()->where('is_available', true)->get()
            ->filter(fn (Movie $movie): bool => $identity->matchesSearch($movie->title, $query))
            ->each(fn (Movie $movie) => $movie->setAttribute(
                'search_display_title',
                $identity->displayTitle($movie->title, $movie->filename),
            ));
        $results = [];

        foreach ($resultPayload['results'] ?? [] as $result) {
            if (! is_array($result) || ! is_string($result['title'] ?? null)
                || ! is_string($result['source_url'] ?? null) || ($result['type'] ?? null) !== 'movie') {
                continue;
            }
            if ($localMovies->contains(fn (Movie $movie): bool => $identity->normalize($movie->title) === $identity->normalize($result['title']))) {
                continue;
            }

            $result['provider'] = 'Aflaam';
            $result['quality_options'] = is_array($result['quality_options'] ?? null) ? $result['quality_options'] : [];
            $result['description'] = Str::limit(trim(strip_tags((string) ($result['description'] ?? ''))), 220);
            $result['token'] = Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR));
            $results[] = $result;
        }

        $searchStatus = (string) ($resultPayload['search_status'] ?? 'SEARCH_FAILED');
        $providerDisplayDiagnostics = [[
            'name' => 'Aflaam',
            'status' => $searchStatus,
            'label' => match ($searchStatus) {
                'MATCH_FOUND' => 'Metadata available',
                'NO_RESULTS_RETURNED' => 'No results returned',
                'NO_MATCH' => 'No matching title/year',
                default => 'Unavailable',
            },
            'message' => match ($searchStatus) {
                'MATCH_FOUND' => 'Matching Aflaam movie details and download qualities were found.',
                'NO_RESULTS_RETURNED' => 'Aflaam returned no movie result cards for this search.',
                'NO_MATCH' => 'Aflaam returned movie cards, but none matched the requested title and release year.',
                default => 'Aflaam search could not be completed. You can retry now.',
            },
        ]];
        $searchIncomplete = $task->status !== 'completed';
        $imports = MovieImport::query()->visibleInRecentDownloads()->latest()->get();
        $metadataNotice = null;

        return view('admin.library.movie-source-results', compact(
            'query', 'results', 'error', 'diagnosticId', 'localMovies',
            'providerDisplayDiagnostics', 'searchIncomplete', 'technicalError',
            'imports', 'metadataNotice',
        ));
    }
}
