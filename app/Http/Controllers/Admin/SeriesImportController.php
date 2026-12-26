<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Episode;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Support\FilmohubSeriesProvider;
use App\Support\MovieImportIdentity;
use App\Support\OfficialSeriesMetadataResolver;
use App\Support\SeriesImportCleaner;
use App\Support\SeriesImportProcessInspector;
use App\Support\SeriesImportProcessLauncher;
use App\Support\SeriesPosterManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class SeriesImportController extends Controller
{
    public function search(Request $request, FilmohubSeriesProvider $provider): View|RedirectResponse
    {
        $validated = $request->validate([
            'query' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        try {
            $results = array_map(function (array $candidate): array {
                $candidate['candidate_token'] = $this->candidateToken($candidate);

                return $candidate;
            }, $provider->search($validated['query']));
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['query' => $exception->getMessage()]);
        }

        return view('admin.library.series-import-search-results', [
            'query' => $validated['query'],
            'results' => $results,
            'inlineSearch' => $request->boolean('inline'),
        ]);
    }

    public function preview(
        Request $request,
        FilmohubSeriesProvider $provider,
        MovieImportIdentity $identity,
    ): View|RedirectResponse {
        $validated = $request->validate([
            'candidate' => ['required', 'string', 'max:20000'],
        ]);
        $candidate = $this->candidateFromToken($validated['candidate']);
        if ($candidate === null) {
            return back()->withErrors(['candidate' => 'This series result has expired. Search again.']);
        }

        try {
            $catalog = $provider->inspect($candidate['source_url']);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['candidate' => $exception->getMessage()]);
        }

        if ($identity->normalize($catalog['title']) !== $identity->normalize($candidate['title'])) {
            return back()->withErrors(['candidate' => 'The selected Filmohub page no longer matches this result. Search again.']);
        }
        if ($catalog['episodes'] === []) {
            return back()->withErrors(['candidate' => 'No downloadable episodes are currently available for this series. Search again.']);
        }

        $catalog = $this->catalogMetadata($catalog, $candidate);

        return view('admin.library.series-import-preview', [
            'catalog' => $catalog,
            'candidateToken' => $validated['candidate'],
        ]);
    }

    public function store(
        Request $request,
        FilmohubSeriesProvider $provider,
        MovieImportIdentity $identity,
        SeriesImportProcessLauncher $launcher,
    ): RedirectResponse|JsonResponse {
        $validated = $request->validate([
            'candidate' => ['required', 'string', 'max:20000'],
        ]);
        $candidate = $this->candidateFromToken($validated['candidate']);
        if ($candidate === null) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'This series result has expired. Search again.'], 422);
            }

            return redirect()->route('admin.library.series.create')
                ->withErrors(['query' => 'This series result has expired. Search again.']);
        }

        try {
            $catalog = $provider->inspect($candidate['source_url']);
        } catch (RuntimeException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 502);
            }

            return redirect()->route('admin.library.series.create')
                ->withErrors(['query' => $exception->getMessage()]);
        }

        if ($identity->normalize($catalog['title']) !== $identity->normalize($candidate['title'])) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'The selected series result no longer matches. Search again.',
                ], 409);
            }

            return redirect()->route('admin.library.series.create')
                ->withErrors(['query' => 'The selected Filmohub page no longer matches this result. Search again.']);
        }
        if ($catalog['episodes'] === []) {
            $message = 'No downloadable episodes are currently available for this series. Search again.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 409);
            }

            return redirect()->route('admin.library.series.create')
                ->withErrors(['query' => $message]);
        }

        $catalog = $this->catalogMetadata($catalog, $candidate);
        $maxSeason = max(array_column($catalog['episodes'], 'season_number'));
        $import = DB::transaction(function () use ($request, $catalog, $maxSeason): SeriesImport {
            $series = Series::query()->where('title', $catalog['title'])->first();
            $officialDescription = is_numeric($catalog['tmdb_id'] ?? null)
                && is_string($catalog['description'] ?? null)
                ? trim($catalog['description'])
                : '';
            if ($series === null) {
                $baseSlug = Str::slug($catalog['title']) ?: 'series';
                $slug = $baseSlug;
                $suffix = 2;
                while (Series::query()->where('slug', $slug)->exists()) {
                    $slug = $baseSlug.'-'.$suffix;
                    $suffix++;
                }

                $series = Series::query()->create([
                    'title' => $catalog['title'],
                    'slug' => $slug,
                    'description' => $officialDescription,
                    'season_count' => $maxSeason,
                    'is_available' => true,
                ]);
            } else {
                $updates = [];
                if ($series->season_count < $maxSeason) {
                    $updates['season_count'] = $maxSeason;
                }
                if ($officialDescription !== '') {
                    $updates['description'] = $officialDescription;
                }
                if ($updates !== []) {
                    $series->update($updates);
                }
            }

            $existingImport = SeriesImport::query()
                ->where('series_id', $series->id)
                ->where('source_url', $catalog['source_url'])
                ->whereIn('status', ['queued', 'starting', 'running'])
                ->latest('id')
                ->first();
            if ($existingImport !== null) {
                return $existingImport;
            }

            $import = $series->imports()->create([
                'user_id' => $request->user()->id,
                'title' => $catalog['title'],
                'source_url' => $catalog['source_url'],
                'status' => 'queued',
                'phase' => 'Queued',
                'total_episodes' => count($catalog['episodes']),
                'source_metadata' => [
                    'year' => $catalog['year'],
                    'imdb_id' => $catalog['imdb_id'],
                    'tmdb_id' => $catalog['tmdb_id'],
                    'original_language' => $catalog['original_language'],
                    'description' => $catalog['description'],
                    'poster_url' => $catalog['poster_url'],
                    'genres' => $catalog['genres'],
                    'metadata_sources' => is_numeric($catalog['tmdb_id'] ?? null) ? ['TMDb'] : [],
                    'metadata_field_sources' => [
                        ...($officialDescription !== '' ? ['description' => 'TMDb'] : []),
                        ...(is_numeric($catalog['tmdb_id'] ?? null) && is_string($catalog['poster_url'] ?? null)
                            ? ['poster' => 'TMDb']
                            : []),
                    ],
                ],
                'idempotency_key' => hash('sha256', $series->id.'|'.$catalog['source_url'].'|'.Str::uuid()),
            ]);

            $import->items()->createMany(array_map(
                static fn (array $episode): array => [
                    'season_number' => $episode['season_number'],
                    'episode_number' => $episode['episode_number'],
                    'title' => $episode['title'],
                    'status' => 'queued',
                ],
                $catalog['episodes'],
            ));

            return $import;
        });

        if ($import->wasRecentlyCreated && $import->status === 'queued' && $import->process_id === null) {
            try {
                $launcher->launch($import);
            } catch (RuntimeException $exception) {
                $import->update([
                    'status' => 'failed',
                    'phase' => 'Failed to start',
                    'error' => $exception->getMessage(),
                ]);
                $import->items()->where('status', 'queued')->update([
                    'status' => 'failed',
                    'phase' => 'Failed to start',
                    'error' => $exception->getMessage(),
                ]);

                $message = 'The series import could not start. '.$exception->getMessage();
                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => $message,
                        'import_id' => (int) $import->getKey(),
                    ], 500);
                }

                return redirect()->route('admin.library.series.create')->with('error', $message);
            }
        }

        $message = $import->wasRecentlyCreated
            ? 'Series import queued. Progress will update below.'
            : 'This series already has an active import.';

        if ($request->expectsJson()) {
            return response()->json([
                'import_id' => (int) $import->getKey(),
                'title' => $import->title,
                'status' => $import->status,
                'message' => $message,
            ], 202);
        }

        return redirect()->route('admin.library.series.create')->with('status', $message);
    }

    /** @param array<string, mixed> $candidate */
    private function candidateToken(array $candidate): string
    {
        return Crypt::encryptString(json_encode([
            ...$candidate,
            'expires_at' => now()->addMinutes(15)->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed>|null */
    private function candidateFromToken(string $token): ?array
    {
        try {
            $candidate = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($candidate)
            || ! is_string($candidate['title'] ?? null)
            || ! is_string($candidate['source_url'] ?? null)
            || ! is_int($candidate['expires_at'] ?? null)
            || $candidate['expires_at'] < now()->timestamp) {
            return null;
        }

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function catalogMetadata(array $catalog, array $candidate): array
    {
        return [
            ...$catalog,
            'year' => $candidate['year'] ?? $catalog['year'],
            'tmdb_id' => $candidate['tmdb_id'] ?? null,
            'original_language' => $candidate['original_language'] ?? null,
            'description' => $candidate['description'] ?? '',
            'poster_url' => $candidate['poster_url'] ?? null,
            'genres' => $candidate['genres'] ?? [],
        ];
    }

    public function index(Request $request, SeriesImportProcessInspector $inspector): JsonResponse
    {
        $staleQueuedImports = SeriesImport::query()
            ->where('status', 'queued')
            ->whereNull('process_id')
            ->where('updated_at', '<=', now()->subMinute())
            ->get(['id']);
        foreach ($staleQueuedImports as $staleImport) {
            $staleImport->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => 'The detached series import process did not claim this import. Retry failed episodes.',
            ]);
            $staleImport->items()->where('status', 'queued')->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => 'The detached series import process did not claim this import.',
            ]);
        }

        $imports = SeriesImport::query()
            ->with(['series:id,title,slug', 'items' => fn ($query) => $query->orderBy('season_number')->orderBy('episode_number')])
            ->needsAttention()
            ->when(! $request->user()->is_admin, fn ($query) => $query->where('user_id', $request->user()->id))
            ->latest('id')
            ->limit(10)
            ->get();

        $imports->each(function (SeriesImport $import) use ($inspector): void {
            if (! in_array($import->status, ['starting', 'running'], true) || $import->process_id === null) {
                return;
            }

            $processRunning = $inspector->isRunning((int) $import->process_id, (int) $import->getKey());
            if ($processRunning === false) {
                $import->items()->where('status', 'running')->update([
                    'status' => 'failed',
                    'phase' => 'Failed',
                    'error' => 'The import process stopped before this episode finished.',
                ]);
                $completed = $import->items()->whereIn('status', ['complete', 'skipped'])->exists();
                $import->update([
                    'status' => $completed ? 'partial' : 'failed',
                    'phase' => 'Failed',
                    'error' => 'The import process stopped unexpectedly. Retry failed episodes.',
                    'process_id' => null,
                ]);
                $import->refresh()->load('items');
            }
        });

        $response = response()->json([
            'imports' => $imports->map(fn (SeriesImport $import): array => [
                'id' => (int) $import->id,
                'title' => $import->title,
                'remove_url' => route('admin.library.series.imports.destroy', $import),
                'can_auto_remove' => $import->user_id === $request->user()->getKey(),
                'status' => $import->status,
                'phase' => $import->phase,
                'progress_percent' => (int) $import->progress_percent,
                'completed_episodes' => (int) $import->completed_episodes,
                'total_episodes' => (int) $import->total_episodes,
                'current_season_number' => $import->current_season_number,
                'current_episode_number' => $import->current_episode_number,
                'downloaded_bytes' => (int) $import->downloaded_bytes,
                'total_bytes' => $import->total_bytes,
                'error' => $import->error,
                'can_retry' => in_array($import->status, ['partial', 'failed'], true)
                    && $import->items->contains(fn ($item): bool => $item->status === 'failed'),
                'can_retry_subtitles' => $import->canRetrySubtitles(),
                'can_mark_subtitles_reviewed' => $import->canRetrySubtitles(),
                'items' => $import->items->map(fn ($item): array => [
                    'season_number' => (int) $item->season_number,
                    'episode_number' => (int) $item->episode_number,
                    'title' => $item->title,
                    'status' => $item->status,
                    'phase' => $item->phase,
                    'progress_percent' => (int) $item->progress_percent,
                    'downloaded_bytes' => (int) $item->downloaded_bytes,
                    'total_bytes' => $item->total_bytes,
                    'subtitle_status' => $item->subtitle_status,
                    'error' => $item->error,
                ])->values(),
            ])->values(),
        ]);

        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    public function retry(Request $request, SeriesImport $seriesImport, SeriesImportProcessLauncher $launcher): RedirectResponse
    {
        abort_unless($request->user()->is_admin || $seriesImport->user_id === $request->user()->id, 404);

        if (! in_array($seriesImport->status, ['partial', 'failed'], true)
            || ! $seriesImport->items()->where('status', 'failed')->exists()) {
            return back()->with('error', 'There are no failed episodes to retry.');
        }

        $seriesImport->items()->where('status', 'failed')->update([
            'status' => 'queued',
            'phase' => null,
            'progress_percent' => 0,
            'downloaded_bytes' => 0,
            'total_bytes' => null,
            'error' => null,
        ]);
        $seriesImport->update([
            'status' => 'queued',
            'phase' => 'Queued',
            'progress_percent' => (int) floor($seriesImport->items()->whereIn('status', ['complete', 'skipped'])->count() / max(1, $seriesImport->total_episodes) * 100),
            'error' => null,
            'process_id' => null,
        ]);

        try {
            $launcher->launch($seriesImport->fresh());
        } catch (RuntimeException $exception) {
            $seriesImport->update([
                'status' => 'failed',
                'phase' => 'Failed to start',
                'error' => $exception->getMessage(),
            ]);
            $seriesImport->items()->where('status', 'queued')->update([
                'status' => 'failed',
                'phase' => 'Failed to start',
                'error' => $exception->getMessage(),
            ]);

            return back()->with('error', 'The failed episodes could not be retried. '.$exception->getMessage());
        }

        return back()->with('status', 'Failed episodes queued for retry.');
    }

    public function retrySubtitles(Request $request, SeriesImport $seriesImport, SeriesImportProcessLauncher $launcher): RedirectResponse
    {
        abort_unless($request->user()->is_admin || $seriesImport->user_id === $request->user()->id, 404);

        $retry = DB::transaction(function () use ($seriesImport): array {
            $import = SeriesImport::query()
                ->with('series')
                ->whereKey($seriesImport->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            if (! $import->canRetrySubtitles()) {
                return [
                    'import_id' => null,
                    'item_ids' => [],
                    'previous_import' => [],
                    'previous_items' => [],
                ];
            }

            $candidates = $import->items()
                ->where('status', 'complete')
                ->whereIn('subtitle_status', SeriesImport::RETRYABLE_SUBTITLE_STATUSES)
                ->orderBy('season_number')
                ->orderBy('episode_number')
                ->lockForUpdate()
                ->get();
            $episodes = $import->series->episodes()
                ->whereIn('season_number', $candidates->pluck('season_number')->unique()->all())
                ->whereIn('episode_number', $candidates->pluck('episode_number')->unique()->all())
                ->get()
                ->keyBy(static fn (Episode $episode): string => $episode->season_number.'-'.$episode->episode_number);
            $disk = Storage::disk('local');
            $itemsToRetry = [];
            foreach ($candidates as $item) {
                $episode = $episodes->get($item->season_number.'-'.$item->episode_number);
                if ($episode?->is_available && $disk->exists($episode->disk_path)) {
                    $itemsToRetry[] = $item;
                }
            }

            if ($itemsToRetry === []) {
                return [
                    'import_id' => null,
                    'item_ids' => [],
                    'previous_import' => [],
                    'previous_items' => [],
                ];
            }

            $previousImport = [
                'status' => $import->status,
                'phase' => $import->phase,
                'progress_percent' => $import->progress_percent,
                'completed_episodes' => $import->completed_episodes,
                'current_season_number' => $import->current_season_number,
                'current_episode_number' => $import->current_episode_number,
                'process_id' => $import->process_id,
                'error' => $import->error,
            ];
            $previousItems = [];
            foreach ($itemsToRetry as $item) {
                $previousItems[] = [
                    'id' => (int) $item->getKey(),
                    'status' => $item->status,
                    'phase' => $item->phase,
                    'progress_percent' => $item->progress_percent,
                    'subtitle_status' => $item->subtitle_status,
                    'error' => $item->error,
                    'source_metadata' => $item->source_metadata,
                ];
                $sourceMetadata = $item->source_metadata ?? [];
                $sourceMetadata['subtitle_only_retry'] = true;
                $sourceMetadata['subtitle_auto_retry_attempted'] = true;
                unset($sourceMetadata['subtitle_auto_retry_after']);
                $item->update([
                    'status' => 'queued',
                    'phase' => 'Retrying Arabic subtitles',
                    'progress_percent' => 0,
                    'subtitle_status' => null,
                    'error' => null,
                    'source_metadata' => $sourceMetadata,
                ]);
            }

            $firstItem = $itemsToRetry[0];
            $completedEpisodes = $import->items()->whereIn('status', ['complete', 'skipped'])->count();
            $import->update([
                'status' => 'queued',
                'phase' => 'Queued for Arabic subtitle retry',
                'progress_percent' => (int) floor($completedEpisodes / max(1, $import->total_episodes) * 100),
                'completed_episodes' => $completedEpisodes,
                'current_season_number' => $firstItem->season_number,
                'current_episode_number' => $firstItem->episode_number,
                'process_id' => null,
                'error' => null,
            ]);

            return [
                'import_id' => (int) $import->getKey(),
                'item_ids' => array_map(static fn ($item): int => (int) $item->getKey(), $itemsToRetry),
                'previous_import' => $previousImport,
                'previous_items' => $previousItems,
            ];
        });

        if ($retry['import_id'] === null) {
            return back()->with('error', 'No completed episodes with missing Arabic subtitles and an available video file were found.');
        }

        try {
            $launcher->launch(SeriesImport::query()->findOrFail($retry['import_id']));
        } catch (RuntimeException $exception) {
            $this->restoreSubtitleRetry($retry);

            return back()->with('error', 'The subtitle retry could not be started. '.$exception->getMessage());
        }

        return back()->with('status', sprintf(
            'Arabic subtitle lookup queued for %d completed episode(s).',
            count($retry['item_ids']),
        ));
    }

    public function markSubtitlesReviewed(Request $request, SeriesImport $seriesImport): RedirectResponse
    {
        abort_unless($request->user()->is_admin || $seriesImport->user_id === $request->user()->id, 404);

        $updatedItems = DB::transaction(function () use ($seriesImport): int {
            $import = SeriesImport::query()->whereKey($seriesImport->getKey())->lockForUpdate()->firstOrFail();
            if (! $import->canRetrySubtitles()) {
                return 0;
            }

            return $import->items()
                ->where('status', 'complete')
                ->whereIn('subtitle_status', SeriesImport::RETRYABLE_SUBTITLE_STATUSES)
                ->update(['subtitle_status' => 'dismissed']);
        });

        if ($updatedItems === 0) {
            return back()->with('error', 'There are no unresolved Arabic subtitle issues to mark as complete.');
        }

        return back()->with('status', 'Subtitle issues marked as complete. Imported episodes were preserved.');
    }

    public function refreshPoster(
        SeriesImport $seriesImport,
        OfficialSeriesMetadataResolver $metadataResolver,
        SeriesPosterManager $posters,
    ): RedirectResponse {
        $seriesImport->loadMissing('series');
        $series = $seriesImport->series;
        if ($series === null) {
            return back()->with('error', 'The series record for this import is unavailable.');
        }

        $sourceMetadata = $seriesImport->source_metadata ?? [];
        $year = is_numeric($sourceMetadata['year'] ?? null) ? (int) $sourceMetadata['year'] : null;
        $tmdbId = is_numeric($sourceMetadata['tmdb_id'] ?? null) ? (int) $sourceMetadata['tmdb_id'] : null;
        try {
            $metadata = $metadataResolver->resolve($series->title, $year, $tmdbId);
        } catch (RuntimeException $exception) {
            return back()->with('error', 'Official series metadata could not be reached. '.$exception->getMessage());
        }

        if ($metadata === null) {
            return back()->with('error', 'No exact official series title match was found.');
        }

        $sourceMetadata = [
            ...$sourceMetadata,
            'year' => $metadata['year'],
            'tmdb_id' => $metadata['tmdb_id'],
            'description' => $metadata['description'],
            'poster_url' => $metadata['poster_url'],
            'metadata_sources' => ['TMDb'],
            'metadata_field_sources' => [
                ...($metadata['description'] !== '' ? ['description' => 'TMDb'] : []),
                ...(is_string($metadata['poster_url']) ? ['poster' => 'TMDb'] : []),
            ],
        ];

        try {
            $posterPath = $posters->applyMetadata($series, $sourceMetadata, true, $seriesImport);
        } catch (RuntimeException $exception) {
            return back()->with('error', 'Official series metadata could not be saved. '.$exception->getMessage());
        }

        if ($posterPath === null) {
            return back()->with('error', 'No official poster is available for this series.');
        }

        return back()->with('status', 'Official series metadata and poster refreshed.');
    }

    /**
     * @param array{
     *     import_id: int,
     *     item_ids: list<int>,
     *     previous_import: array<string, mixed>,
     *     previous_items: list<array<string, mixed>>
     * } $retry
     */
    private function restoreSubtitleRetry(array $retry): void
    {
        DB::transaction(function () use ($retry): void {
            $import = SeriesImport::query()->whereKey($retry['import_id'])->lockForUpdate()->firstOrFail();
            if ($import->status !== 'queued' || $import->process_id !== null) {
                return;
            }

            $import->update($retry['previous_import']);
            foreach ($retry['previous_items'] as $previousItem) {
                $item = $import->items()->whereKey($previousItem['id'])->lockForUpdate()->first();
                if ($item === null || $item->status !== 'queued') {
                    continue;
                }

                $item->update([
                    'status' => $previousItem['status'],
                    'phase' => $previousItem['phase'],
                    'progress_percent' => $previousItem['progress_percent'],
                    'subtitle_status' => $previousItem['subtitle_status'],
                    'error' => $previousItem['error'],
                    'source_metadata' => $previousItem['source_metadata'],
                ]);
            }
        });
    }

    public function destroy(Request $request, SeriesImport $seriesImport, SeriesImportCleaner $cleaner): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->is_admin || $seriesImport->user_id === $request->user()->id, 404);

        $result = $cleaner->cancelOrRemove((int) $seriesImport->getKey());

        if ($request->expectsJson()) {
            return match ($result) {
                'cancelled' => response()->json(['removed' => false, 'status' => 'cancelled'], 202),
                'removed' => response()->json(['removed' => true], 200),
                'temporary_files_failed' => response()->json([
                    'removed' => true,
                    'message' => 'The import was removed, but its temporary files could not be cleaned up.',
                ], 200),
                'running' => response()->json([
                    'removed' => false,
                    'message' => 'This series import is still shutting down. Try removing it again shortly.',
                ], 409),
                'process_unknown' => response()->json([
                    'removed' => false,
                    'message' => 'The import process state could not be verified. Try again shortly.',
                ], 409),
                default => response()->json([
                    'removed' => false,
                    'message' => 'Only active, partial, failed, cancelled, or completed imports with subtitle issues can be removed.',
                ], 409),
            };
        }

        return match ($result) {
            'cancelled' => back()->with('status', 'Series import canceled.'),
            'removed' => back()->with('status', 'Series import removed. Completed episodes were preserved.'),
            'running' => back()->with('error', 'This series import is still shutting down. Try removing it again shortly.'),
            'temporary_files_failed' => back()->with('error', 'The series import was removed, but its temporary files could not be cleaned up.'),
            default => back()->with('error', 'Only active, partial, failed, cancelled, or completed imports with subtitle issues can be removed.'),
        };
    }
}
