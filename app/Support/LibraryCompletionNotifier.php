<?php

namespace App\Support;

use App\Models\Movie;
use App\Models\SeriesImport;
use App\Models\User;
use App\Notifications\NewMovieAvailable;
use App\Notifications\NewSeriesAvailable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class LibraryCompletionNotifier
{
    public function notifyMovie(Movie $movie, bool $initializeRecipients = false): bool
    {
        return $this->notify(
            $movie,
            'new_movie_notification_recipient_ids',
            'new_movie_notifications_sent_to',
            'new_movie_notification_sent_at',
            $initializeRecipients,
            fn (User $user) => $user->notify(new NewMovieAvailable($movie)),
            ['movie_id' => $movie->getKey()],
            'A new-movie notification could not be sent.',
        );
    }

    public function notifySeries(SeriesImport $import, bool $initializeRecipients = false): bool
    {
        $import->loadMissing('series');

        return $this->notify(
            $import,
            'new_series_notification_recipient_ids',
            'new_series_notifications_sent_to',
            'new_series_notification_sent_at',
            $initializeRecipients,
            fn (User $user) => $user->notify(new NewSeriesAvailable($import->series)),
            [
                'import_id' => $import->getKey(),
                'series_id' => $import->series_id,
            ],
            'A new-series notification could not be sent.',
        );
    }

    /**
     * @param  array<string, int|string>  $context
     */
    private function notify(
        Model $media,
        string $recipientIdsKey,
        string $sentUserIdsKey,
        string $sentAtKey,
        bool $initializeRecipients,
        callable $send,
        array $context,
        string $failureMessage,
    ): bool {
        $metadata = is_array($media->getAttribute('source_metadata'))
            ? $media->getAttribute('source_metadata')
            : [];
        if (isset($metadata[$sentAtKey])) {
            return true;
        }

        if (! array_key_exists($recipientIdsKey, $metadata)) {
            if (! $initializeRecipients) {
                return false;
            }

            $metadata[$recipientIdsKey] = User::query()
                ->whereNotNull('email')
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
            $media->setAttribute('source_metadata', $metadata);
            $media->save();
        }

        $recipientIds = is_array($metadata[$recipientIdsKey])
            ? array_values(array_unique(array_map('intval', $metadata[$recipientIdsKey])))
            : [];
        $sentUserIds = is_array($metadata[$sentUserIdsKey] ?? null)
            ? array_values(array_unique(array_map('intval', $metadata[$sentUserIdsKey])))
            : [];
        $pendingUserIds = array_values(array_diff($recipientIds, $sentUserIds));
        $users = User::query()
            ->whereIn('id', $pendingUserIds)
            ->whereNotNull('email')
            ->orderBy('id')
            ->get();
        $existingPendingUserIds = $users->modelKeys();
        $removedUserIds = array_values(array_diff($pendingUserIds, $existingPendingUserIds));

        if ($removedUserIds !== []) {
            $recipientIds = array_values(array_diff($recipientIds, $removedUserIds));
            $metadata[$recipientIdsKey] = $recipientIds;
            $media->setAttribute('source_metadata', $metadata);
            $media->save();
        }

        $failed = false;
        foreach ($users as $user) {
            try {
                retry(
                    [250, 500],
                    fn () => $send($user),
                    when: fn (Throwable $exception): bool => $exception instanceof TransportExceptionInterface,
                );
                $sentUserIds[] = (int) $user->getKey();
                $metadata[$sentUserIdsKey] = $sentUserIds;
                $media->setAttribute('source_metadata', $metadata);
                $media->save();
            } catch (Throwable $exception) {
                $failed = true;
                Log::error($failureMessage, [
                    ...$context,
                    'user_id' => $user->getKey(),
                    'exception' => $exception::class,
                    'message' => mb_substr($exception->getMessage(), 0, 500),
                ]);
            }
        }

        if ($failed || count($sentUserIds) < count($recipientIds)) {
            return false;
        }

        $metadata[$sentAtKey] = now()->toIso8601String();
        $media->setAttribute('source_metadata', $metadata);
        $media->save();

        return true;
    }
}
