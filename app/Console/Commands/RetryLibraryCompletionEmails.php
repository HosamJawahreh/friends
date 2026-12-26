<?php

namespace App\Console\Commands;

use App\Models\Movie;
use App\Models\SeriesImport;
use App\Support\LibraryCompletionNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

#[Signature('friends:retry-library-completion-emails')]
#[Description('Retry library completion emails that were not delivered to every recipient.')]
class RetryLibraryCompletionEmails extends Command
{
    public function handle(LibraryCompletionNotifier $notifier): int
    {
        $attemptedMovies = 0;
        $failedMovies = 0;
        Movie::query()
            ->where('is_available', true)
            ->whereNotNull('source_metadata')
            ->orderBy('id')
            ->chunkById(100, function (Collection $movies) use ($notifier, &$attemptedMovies, &$failedMovies): void {
                foreach ($movies as $movie) {
                    $metadata = $movie->source_metadata ?? [];
                    if (! is_array($metadata)
                        || ! array_key_exists('new_movie_notification_recipient_ids', $metadata)
                        || isset($metadata['new_movie_notification_sent_at'])) {
                        continue;
                    }

                    $attemptedMovies++;
                    if (! $notifier->notifyMovie($movie)) {
                        $failedMovies++;
                    }
                }
            });

        $attemptedSeries = 0;
        $failedSeries = 0;
        SeriesImport::query()
            ->where('status', 'complete')
            ->whereNotNull('source_metadata')
            ->with('series')
            ->orderBy('id')
            ->chunkById(100, function (Collection $imports) use ($notifier, &$attemptedSeries, &$failedSeries): void {
                foreach ($imports as $import) {
                    $metadata = $import->source_metadata ?? [];
                    if (! is_array($metadata)
                        || ! array_key_exists('new_series_notification_recipient_ids', $metadata)
                        || isset($metadata['new_series_notification_sent_at'])) {
                        continue;
                    }

                    $attemptedSeries++;
                    if (! $notifier->notifySeries($import)) {
                        $failedSeries++;
                    }
                }
            });

        $this->info(sprintf(
            'Retried %d movie and %d series email deliveries; %d movie and %d series still need attention.',
            $attemptedMovies,
            $attemptedSeries,
            $failedMovies,
            $failedSeries,
        ));

        return $failedMovies + $failedSeries === 0 ? self::SUCCESS : self::FAILURE;
    }
}
