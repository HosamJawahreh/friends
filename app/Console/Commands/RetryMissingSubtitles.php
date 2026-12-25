<?php

namespace App\Console\Commands;

use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\SeriesImport;
use App\Models\SeriesImportItem;
use App\Support\MovieSubtitleRetryService;
use App\Support\SeriesImportProcessLauncher;
use App\Support\SubsourceSubtitleProvider;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

#[Signature('friends:retry-missing-subtitles')]
#[Description('Retry missing Arabic subtitles once after the provider cache expires.')]
class RetryMissingSubtitles extends Command
{
    public function handle(MovieSubtitleRetryService $movieSubtitleRetry, SeriesImportProcessLauncher $launcher): int
    {
        $this->scheduleMissingMovieRetries();
        $this->scheduleMissingSeriesRetries();

        if ($this->hasActiveImports()) {
            return self::SUCCESS;
        }

        $seriesImport = $this->findDueSeriesImport();
        if ($seriesImport !== null) {
            return $this->retrySeriesSubtitles($seriesImport, $launcher);
        }

        $movie = $this->findDueMovie();
        if ($movie !== null) {
            return $this->retryMovieSubtitle($movie, $movieSubtitleRetry);
        }

        return self::SUCCESS;
    }

    private function scheduleMissingMovieRetries(): void
    {
        Movie::query()
            ->where('is_available', true)
            ->whereNull('subtitle_path')
            ->whereNotNull('source_metadata')
            ->chunkById(100, function (EloquentCollection $movies): void {
                foreach ($movies as $movie) {
                    $sourceMetadata = $movie->source_metadata ?? [];
                    if (! in_array($sourceMetadata['subtitle_status'] ?? null, SeriesImport::RETRYABLE_SUBTITLE_STATUSES, true)
                        || isset($sourceMetadata['subtitle_auto_retry_after'])
                        || ($sourceMetadata['subtitle_auto_retry_attempted'] ?? false) === true) {
                        continue;
                    }

                    $sourceMetadata['subtitle_auto_retry_after'] = $this->retryAfterTimestamp();
                    $movie->update(['source_metadata' => $sourceMetadata]);
                }
            });
    }

    private function scheduleMissingSeriesRetries(): void
    {
        $itemsQuery = static fn (HasMany $query): HasMany => $query
            ->where('status', 'complete')
            ->whereIn('subtitle_status', SeriesImport::RETRYABLE_SUBTITLE_STATUSES);
        $itemsExistsQuery = static fn (Builder $query): Builder => $query
            ->where('status', 'complete')
            ->whereIn('subtitle_status', SeriesImport::RETRYABLE_SUBTITLE_STATUSES);

        SeriesImport::query()
            ->whereIn('status', ['complete', 'partial'])
            ->whereHas('items', $itemsExistsQuery)
            ->with(['items' => $itemsQuery])
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $imports): void {
                foreach ($imports as $import) {
                    foreach ($import->items as $item) {
                        $sourceMetadata = $item->source_metadata ?? [];
                        if (isset($sourceMetadata['subtitle_auto_retry_after'])
                            || ($sourceMetadata['subtitle_auto_retry_attempted'] ?? false) === true) {
                            continue;
                        }

                        $sourceMetadata['subtitle_auto_retry_after'] = $this->retryAfterTimestamp();
                        $item->update(['source_metadata' => $sourceMetadata]);
                    }
                }
            });
    }

    private function retryAfterTimestamp(): string
    {
        return now()
            ->addHours(SubsourceSubtitleProvider::CACHE_HOURS)
            ->toIso8601String();
    }

    private function hasActiveImports(): bool
    {
        return MovieImport::query()
            ->whereIn('status', ['queued', 'starting', 'running', 'publishing'])
            ->exists()
            || SeriesImport::query()
                ->whereIn('status', ['queued', 'starting', 'running', 'finalizing'])
                ->exists();
    }

    private function findDueSeriesImport(): ?SeriesImport
    {
        $itemsQuery = static fn (HasMany $query): HasMany => $query
            ->where('status', 'complete')
            ->whereIn('subtitle_status', SeriesImport::RETRYABLE_SUBTITLE_STATUSES);
        $itemsExistsQuery = static fn (Builder $query): Builder => $query
            ->where('status', 'complete')
            ->whereIn('subtitle_status', SeriesImport::RETRYABLE_SUBTITLE_STATUSES);
        $dueImport = null;

        SeriesImport::query()
            ->whereIn('status', ['complete', 'partial'])
            ->whereHas('items', $itemsExistsQuery)
            ->with(['items' => $itemsQuery, 'series'])
            ->orderBy('id')
            ->chunkById(50, function (EloquentCollection $imports) use (&$dueImport): bool {
                foreach ($imports as $import) {
                    if ($import->items->contains(fn (SeriesImportItem $item): bool => $this->isDue($item->source_metadata ?? []))) {
                        $dueImport = $import;

                        return false;
                    }
                }

                return true;
            });

        return $dueImport;
    }

    private function findDueMovie(): ?Movie
    {
        $dueMovie = null;

        Movie::query()
            ->where('is_available', true)
            ->whereNull('subtitle_path')
            ->whereNotNull('source_metadata')
            ->orderBy('id')
            ->chunkById(100, function (EloquentCollection $movies) use (&$dueMovie): bool {
                foreach ($movies as $movie) {
                    if ($this->isDue($movie->source_metadata ?? [])) {
                        $dueMovie = $movie;

                        return false;
                    }
                }

                return true;
            });

        return $dueMovie;
    }

    /**
     * @param  array<string, mixed>  $sourceMetadata
     */
    private function isDue(array $sourceMetadata): bool
    {
        $retryAfter = $sourceMetadata['subtitle_auto_retry_after'] ?? null;
        $timestamp = is_string($retryAfter) ? strtotime($retryAfter) : false;

        return $timestamp !== false && $timestamp <= now()->timestamp;
    }

    private function retrySeriesSubtitles(SeriesImport $candidate, SeriesImportProcessLauncher $launcher): int
    {
        $retry = DB::transaction(function () use ($candidate): ?array {
            $import = SeriesImport::query()
                ->with('series')
                ->whereKey($candidate->getKey())
                ->lockForUpdate()
                ->first();
            if ($import === null || ! in_array($import->status, ['complete', 'partial'], true) || ! $import->canRetrySubtitles()) {
                return null;
            }

            $candidates = $import->items()
                ->where('status', 'complete')
                ->whereIn('subtitle_status', SeriesImport::RETRYABLE_SUBTITLE_STATUSES)
                ->orderBy('season_number')
                ->orderBy('episode_number')
                ->lockForUpdate()
                ->get()
                ->filter(fn (SeriesImportItem $item): bool => $this->isDue($item->source_metadata ?? []));
            if ($candidates->isEmpty()) {
                return null;
            }

            $episodes = $import->series?->episodes()
                ->whereIn('season_number', $candidates->pluck('season_number')->unique()->all())
                ->whereIn('episode_number', $candidates->pluck('episode_number')->unique()->all())
                ->get()
                ->keyBy(static fn ($episode): string => $episode->season_number.'-'.$episode->episode_number)
                ?? collect();
            $disk = Storage::disk('local');
            $itemsToRetry = [];

            foreach ($candidates as $item) {
                $sourceMetadata = $item->source_metadata ?? [];
                $episode = $episodes->get($item->season_number.'-'.$item->episode_number);
                if (! $episode?->is_available || ! $disk->exists($episode->disk_path)) {
                    $sourceMetadata['subtitle_auto_retry_attempted'] = true;
                    unset($sourceMetadata['subtitle_auto_retry_after']);
                    $item->update(['source_metadata' => $sourceMetadata]);
                    Log::notice('Automatic subtitle retry skipped because episode media is unavailable.', [
                        'import_id' => $import->getKey(),
                        'season' => $item->season_number,
                        'episode' => $item->episode_number,
                    ]);

                    continue;
                }

                if (is_string($episode->subtitle_path) && $disk->exists($episode->subtitle_path)) {
                    $sourceMetadata['subtitle_auto_retry_attempted'] = true;
                    unset($sourceMetadata['subtitle_auto_retry_after']);
                    $item->update([
                        'subtitle_status' => 'attached',
                        'source_metadata' => $sourceMetadata,
                    ]);

                    continue;
                }

                $itemsToRetry[] = $item;
            }

            if ($itemsToRetry === []) {
                return null;
            }

            $completedEpisodes = $import->items()->whereIn('status', ['complete', 'skipped'])->count();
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
                $sourceMetadata['subtitle_auto_retry_in_progress'] = true;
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
            $import->update([
                'status' => 'queued',
                'phase' => 'Queued for automatic Arabic subtitle retry',
                'progress_percent' => (int) floor($completedEpisodes / max(1, $import->total_episodes) * 100),
                'completed_episodes' => $completedEpisodes,
                'current_season_number' => $firstItem->season_number,
                'current_episode_number' => $firstItem->episode_number,
                'process_id' => null,
                'error' => null,
            ]);

            return [
                'import_id' => (int) $import->getKey(),
                'item_count' => count($itemsToRetry),
                'previous_import' => $previousImport,
                'previous_items' => $previousItems,
            ];
        });

        if ($retry === null) {
            return self::SUCCESS;
        }

        try {
            $launcher->launch(SeriesImport::query()->findOrFail($retry['import_id']));
        } catch (RuntimeException $exception) {
            $this->restoreSeriesRetry($retry);
            Log::error('Automatic series subtitle retry could not be launched.', [
                'import_id' => $retry['import_id'],
                'exception' => $exception::class,
            ]);
            $this->error('Automatic subtitle retry could not start: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Queued automatic Arabic subtitle retry for %d episode(s).', $retry['item_count']));

        return self::SUCCESS;
    }

    /**
     * @param  array{
     *     import_id: int,
     *     item_count: int,
     *     previous_import: array<string, mixed>,
     *     previous_items: list<array<string, mixed>>
     * }  $retry
     */
    private function restoreSeriesRetry(array $retry): void
    {
        DB::transaction(function () use ($retry): void {
            $import = SeriesImport::query()->whereKey($retry['import_id'])->lockForUpdate()->first();
            if ($import === null || $import->status !== 'queued' || $import->process_id !== null) {
                return;
            }

            $import->update($retry['previous_import']);
            foreach ($retry['previous_items'] as $previousItem) {
                $item = SeriesImportItem::query()->whereKey($previousItem['id'])->first();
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

    private function retryMovieSubtitle(Movie $candidate, MovieSubtitleRetryService $movieSubtitleRetry): int
    {
        $result = $movieSubtitleRetry->retry($candidate);
        if ($result === 'failed') {
            $this->error('Arabic subtitle retry failed for '.$candidate->title.'.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
