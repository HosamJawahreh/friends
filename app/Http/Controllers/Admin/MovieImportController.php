<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\MovieImportIdentity;
use App\Support\MovieImportProcessLauncher;
use App\Support\MovieSourceAggregator;
use App\Support\MovieSourceRegistry;
use App\Support\OfficialMovieMetadataResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MovieImportController extends Controller
{
    private const SEARCH_SNAPSHOT_MINUTES = 10;

    private const SEARCH_SNAPSHOT_SESSION_KEY = 'movie_search_snapshot';

    private const SEARCH_SNAPSHOT_SESSION_MARKER = 'movie_search_snapshot_session';

    public function search(Request $request, MovieImportIdentity $identity, MovieSourceAggregator $aggregator, MovieSourceRegistry $registry): View|RedirectResponse|Response
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:100'],
        ]);
        $query = trim($data['title']);

        $sessionSnapshot = $request->session()->pull(self::SEARCH_SNAPSHOT_SESSION_MARKER) === true
            ? $request->session()->get(self::SEARCH_SNAPSHOT_SESSION_KEY)
            : null;
        if (is_array($sessionSnapshot)
            && ($sessionSnapshot['query'] ?? null) === $query
            && is_array($sessionSnapshot['matches'] ?? null)
            && is_int($sessionSnapshot['expires_at'] ?? null)
            && $sessionSnapshot['expires_at'] >= now()->timestamp) {
            $snapshotId = is_string($sessionSnapshot['snapshot_id'] ?? null)
                && preg_match('/^[0-9a-f-]{36}$/i', $sessionSnapshot['snapshot_id']) === 1
                ? $sessionSnapshot['snapshot_id']
                : null;

            return $this->searchResults($query, $sessionSnapshot['matches'], null, $identity, $registry, $request->user(), $snapshotId);
        }

        $snapshotId = $request->session()->pull('movie_search_snapshot_id');
        if (is_string($snapshotId) && preg_match('/^[0-9a-f-]{36}$/i', $snapshotId) === 1) {
            try {
                $snapshot = Cache::get($this->searchSnapshotCacheKey((int) $request->user()->getKey(), $snapshotId));
            } catch (Throwable) {
                $snapshot = null;
            }
            if (is_array($snapshot) && ($snapshot['query'] ?? null) === $query && is_array($snapshot['matches'] ?? null)) {
                return $this->searchResults($query, $snapshot['matches'], null, $identity, $registry, $request->user(), $snapshotId);
            }
        }

        try {
            $aggregate = $aggregator->search($query);
            $matches = $aggregate['matches'];
            $error = $aggregate['error'];
            $snapshotId = (string) Str::uuid();
            try {
                Cache::put($this->searchSnapshotCacheKey((int) $request->user()->getKey(), $snapshotId), [
                    'query' => $query,
                    'matches' => $matches,
                ], now()->addMinutes(self::SEARCH_SNAPSHOT_MINUTES));
            } catch (Throwable) {
                $snapshotId = null;
            }
            $request->session()->put(self::SEARCH_SNAPSHOT_SESSION_KEY, [
                'query' => $query,
                'matches' => $matches,
                'snapshot_id' => $snapshotId,
                'expires_at' => now()->addMinutes(self::SEARCH_SNAPSHOT_MINUTES)->timestamp,
            ]);

            return $this->searchResults($query, $matches, $error, $identity, $registry, $request->user(), $snapshotId);
        } catch (Throwable) {
            return $this->searchResults($query, [], 'Movie search could not be completed. Try again later.', $identity, $registry, $request->user());
        }
    }

    public function select(Request $request, MovieSourceRegistry $registry): View|RedirectResponse
    {
        $token = $request->validate(['candidate' => ['required', 'string', 'max:20000']])['candidate'];
        try {
            $movie = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return back()->withErrors(['candidate' => 'This movie preview has expired. Search again.']);
        }

        if (! is_array($movie) || ! is_string($movie['provider'] ?? null)
            || ! $registry->supports($movie['provider'])
            || ! is_string($movie['title'] ?? null) || ! is_string($movie['source_url'] ?? null)
            || ! is_array($movie['quality_options'] ?? null) || $movie['quality_options'] === []) {
            return back()->withErrors(['candidate' => 'This movie preview is invalid. Search again.']);
        }

        if (! is_string($movie['idempotency_key'] ?? null) || preg_match('/^[0-9a-f-]{36}$/i', $movie['idempotency_key']) !== 1) {
            $movie['idempotency_key'] = (string) Str::uuid();
        }
        $token = Crypt::encryptString(json_encode($movie, JSON_THROW_ON_ERROR));

        return view('admin.library.movie-selected', ['movie' => $movie, 'token' => $token]);
    }

    public function store(
        Request $request,
        MovieImportIdentity $identity,
        MovieSourceRegistry $registry,
        OfficialMovieMetadataResolver $metadataResolver,
    ): View|RedirectResponse|JsonResponse {
        $data = $request->validate([
            'candidate' => ['required', 'string', 'max:20000'],
            'variant' => ['required', 'integer', 'min:0', 'max:20'],
        ]);

        try {
            $movie = json_decode(Crypt::decryptString($data['candidate']), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $this->importError($request, 'candidate', 'This movie preview has expired. Search again.');
        }

        $variant = is_array($movie['quality_options'] ?? null)
            ? ($movie['quality_options'][(int) $data['variant']] ?? null)
            : null;
        $provider = is_array($movie) ? ($movie['provider'] ?? null) : null;
        if (! is_array($movie) || ! is_string($provider) || ! $registry->supports($provider)
            || ! is_string($movie['title'] ?? null) || ! is_string($movie['source_url'] ?? null)
            || ! is_array($variant) || ! is_string($variant['quality'] ?? null)
            || preg_match('/^\d{3,4}p$/', $variant['quality']) !== 1) {
            return $this->importError($request, 'variant', 'This download choice has expired. Select the movie again.');
        }
        $movie = $metadataResolver->enrich($movie);

        $candidates = is_array($variant['candidates'] ?? null) ? $variant['candidates'] : [];
        if ($candidates === [] && is_string($variant['download_page_url'] ?? null)) {
            $candidates = [[
                'provider' => $provider,
                'source_url' => $movie['source_url'],
                'download_page_url' => $variant['download_page_url'],
            ]];
        }
        $candidates = array_values(array_filter(array_map(function (mixed $candidate) use ($variant): mixed {
            if (! is_array($candidate)) {
                return null;
            }
            $candidate['quality'] = is_string($candidate['quality'] ?? null)
                ? $candidate['quality']
                : $variant['quality'];
            $candidate['original_language'] = is_string($candidate['original_language'] ?? null)
                && preg_match('/^[a-z]{2,3}$/i', $candidate['original_language']) === 1
                    ? strtolower($candidate['original_language'])
                    : null;

            return $candidate;
        }, $candidates), function (mixed $candidate) use ($registry): bool {
            return is_array($candidate)
                && is_string($candidate['provider'] ?? null)
                && $registry->supports($candidate['provider'])
                && is_string($candidate['source_url'] ?? null)
                && is_string($candidate['download_page_url'] ?? null)
                && is_string($candidate['quality'] ?? null)
                && preg_match('/^\d{3,4}p$/', $candidate['quality']) === 1;
        }));
        if ($candidates === []) {
            return $this->importError($request, 'variant', 'This download choice has expired. Select the movie again.');
        }
        $primaryCandidate = $candidates[0];

        $title = trim($movie['title']);
        $idempotencyKey = (string) ($movie['idempotency_key'] ?? Str::uuid());
        $existingImport = MovieImport::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existingImport !== null) {
            if ($request->boolean('inline')) {
                return $this->inlineImportQueued($request, $existingImport);
            }

            return $this->redirectAfterImport($movie)
                ->with('status', 'Movie import queued. The library will make it playable after FFprobe and FFmpeg verify the downloaded file.');
        }
        if ($title === '' || mb_strlen($title) > 255 || $identity->exists($title)) {
            return $this->importError($request, 'candidate', 'This movie is already in the library or cannot be imported.');
        }

        $displayTitle = $title;
        $year = $movie['year'] ?? null;
        if (is_numeric($year) && preg_match('/\b'.preg_quote((string) $year, '/').'\b/', $displayTitle) !== 1) {
            $displayTitle .= ' ('.(int) $year.')';
        }
        $import = MovieImport::query()->firstOrCreate(['idempotency_key' => $idempotencyKey], [
            'user_id' => $request->user()->getKey(),
            'title' => $displayTitle,
            'description' => Str::limit(trim(strip_tags((string) ($movie['description'] ?? ''))), 2000, ''),
            'source' => $primaryCandidate['provider'],
            'source_url' => $primaryCandidate['source_url'],
            'poster_url' => $movie['poster_url'] ?? null,
            'status' => 'queued',
            'phase' => 'Queued',
            'progress_percent' => 0,
            'downloaded_bytes' => 0,
            'source_metadata' => [
                'provider' => $primaryCandidate['provider'],
                'external_id' => (string) ($movie['external_id'] ?? ''),
                'original_title' => (string) ($movie['original_title'] ?? $title),
                'year' => is_numeric($year) ? (int) $year : null,
                'genres' => $movie['genres'] ?? [],
                'duration' => $movie['duration'] ?? null,
                'imdb_id' => $movie['imdb_id'] ?? null,
                'tmdb_id' => $movie['tmdb_id'] ?? null,
                'metadata_sources' => $movie['metadata_sources'] ?? [],
                'metadata_field_sources' => $movie['metadata_field_sources'] ?? [],
                'original_language' => is_string($primaryCandidate['original_language'] ?? null)
                    ? $primaryCandidate['original_language']
                    : null,
                'download_candidates' => $candidates,
                'selected_provider' => $primaryCandidate['provider'],
                'selected_source_url' => $primaryCandidate['source_url'],
                'selected_quality' => $variant['quality'],
                'selected_download_page_url' => $primaryCandidate['download_page_url'],
            ],
        ]);

        if ($import->wasRecentlyCreated) {
            try {
                app(MovieImportProcessLauncher::class)->launch($import);
            } catch (Throwable $exception) {
                Log::error('Movie import process launch failed.', [
                    'import_id' => $import->getKey(),
                    'provider' => $import->source,
                    'exception' => $exception::class,
                ]);
                $import->update([
                    'status' => 'failed',
                    'phase' => 'Launch failed',
                    'process_id' => null,
                    'error' => 'The independent movie import process could not be started.',
                ]);

                $message = 'The movie download could not be started. Check Recent downloads for the failed import and retry it.';

                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => $message,
                        'import_id' => (int) $import->getKey(),
                    ], 500);
                }

                return $this->redirectAfterImport($movie)->withErrors(['import' => $message]);
            }
        }

        if ($request->boolean('inline')) {
            return $this->inlineImportQueued($request, $import);
        }

        return $this->redirectAfterImport($movie)
            ->with('status', 'Movie import queued. The library will make it playable after FFprobe and FFmpeg verify the downloaded file.');
    }

    private function inlineImportQueued(Request $request, MovieImport $import): JsonResponse|RedirectResponse
    {
        $message = 'Movie import queued. The library will make it playable after FFprobe and FFmpeg verify the downloaded file.';

        if ($request->expectsJson()) {
            return response()->json([
                'import_id' => (int) $import->getKey(),
                'title' => $import->title,
                'status' => $import->status,
                'message' => $message,
            ], 202);
        }

        return redirect()->route('home')->with('status', $message);
    }

    private function importError(Request $request, string $field, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'errors' => [$field => [$message]],
            ], 422);
        }

        return back()->withErrors([$field => $message]);
    }

    /** @param list<array<string, mixed>> $matches */
    private function searchResults(string $query, array $matches, ?string $error, MovieImportIdentity $identity, MovieSourceRegistry $registry, User $user, ?string $snapshotId = null): View
    {
        $localMovies = Movie::query()->where('is_available', true)->get()
            ->filter(fn (Movie $movie): bool => $identity->matchesSearch($movie->title, $query))
            ->each(fn (Movie $movie) => $movie->setAttribute(
                'search_display_title',
                $identity->displayTitle($movie->title, $movie->filename),
            ));
        $results = [];
        foreach ($matches as $result) {
            if (! is_string($result['title'] ?? null) || ! is_string($result['source_url'] ?? null)
                || ($result['type'] ?? null) !== 'movie') {
                continue;
            }
            if ($localMovies->contains(fn (Movie $movie): bool => $identity->normalize($movie->title) === $identity->normalize($result['title']))) {
                continue;
            }
            $result['quality_options'] = is_array($result['quality_options'] ?? null) ? $result['quality_options'] : [];
            if ($result['quality_options'] === []) {
                continue;
            }
            $result['metadata_sources'] = is_array($result['metadata_sources'] ?? null) ? $result['metadata_sources'] : [];
            $result['description'] = Str::limit(trim(strip_tags((string) ($result['description'] ?? ''))), 220);
            $result['search_query'] = $query;
            $result['search_snapshot_id'] = $snapshotId;
            $result['idempotency_key'] = (string) Str::uuid();
            $result['token'] = Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR));
            $results[] = $result;
        }
        $diagnosticId = $error === null ? null : (string) Str::uuid();
        $searchIncomplete = $error !== null;
        $imports = MovieImport::query()->visibleInRecentDownloads()
            ->when(! $user->is_admin, fn ($query) => $query->where('user_id', $user->id))
            ->latest()
            ->get();
        $metadataNotice = null;
        $technicalError = null;
        $supportedProviderIds = $registry->providerIds();

        return view('admin.library.movie-source-results', compact(
            'query', 'results', 'error', 'diagnosticId', 'localMovies',
            'searchIncomplete', 'technicalError', 'imports', 'metadataNotice',
            'supportedProviderIds', 'user',
        ));
    }

    /** @param array<string, mixed> $movie */
    private function redirectAfterImport(array $movie): RedirectResponse
    {
        $query = trim((string) ($movie['search_query'] ?? ''));
        if ($query !== '' && mb_strlen($query) <= 100) {
            session()->flash(self::SEARCH_SNAPSHOT_SESSION_MARKER, true);
            $snapshotId = $movie['search_snapshot_id'] ?? null;
            if (is_string($snapshotId) && preg_match('/^[0-9a-f-]{36}$/i', $snapshotId) === 1) {
                session()->flash('movie_search_snapshot_id', $snapshotId);
            }

            return redirect()->route('admin.library.movies.source-search', ['title' => $query]);
        }

        return redirect()->route('admin.library.movies.create');
    }

    private function searchSnapshotCacheKey(int $userId, string $snapshotId): string
    {
        return 'movie-source:search-snapshot:'.$userId.':'.$snapshotId;
    }
}
