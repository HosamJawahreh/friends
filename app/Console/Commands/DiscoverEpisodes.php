<?php

namespace App\Console\Commands;

use App\Models\Episode;
use App\Support\EpisodeFilename;
use App\Support\PrivatePosterManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class DiscoverEpisodes extends Command
{
    protected $signature = 'friends:discover-episodes';

    protected $description = 'Index actual MP4 files and prepare private episode covers';

    public function handle(PrivatePosterManager $posterManager): int
    {
        $disk = Storage::disk('local');

        for ($season = 1; $season <= 10; $season++) {
            $disk->makeDirectory('friends/'.sprintf('Season %02d', $season));
        }

        $matches = [];

        foreach ($disk->allFiles('friends') as $relativePath) {
            if (strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)) !== 'mp4') {
                continue;
            }

            $filename = basename($relativePath);
            $parsed = EpisodeFilename::parse($filename);

            if ($parsed === null) {
                $this->components->warn("Skipped unrecognized filename: {$filename}");

                continue;
            }

            $key = $parsed['season'].':'.$parsed['episode'];
            $basePath = pathinfo($relativePath, PATHINFO_DIRNAME).'/'.pathinfo($relativePath, PATHINFO_FILENAME);
            $subtitlePath = null;

            foreach (['vtt', 'srt'] as $extension) {
                if ($disk->exists($basePath.'.'.$extension)) {
                    $subtitlePath = $basePath.'.'.$extension;

                    break;
                }
            }

            $matches[$key][] = [
                'metadata' => $parsed,
                'filename' => $filename,
                'disk_path' => $relativePath,
                'subtitle_path' => $subtitlePath,
            ];
        }

        Episode::query()->update(['is_available' => false]);
        $indexed = 0;
        $existingPosters = 0;
        $embeddedPosters = 0;
        $generatedPosters = 0;
        $posterFailures = 0;

        foreach ($matches as $entries) {
            if (count($entries) > 1) {
                $this->components->warn(
                    'Skipped duplicate files for S'.sprintf('%02d', $entries[0]['metadata']['season']).
                    'E'.sprintf('%02d', $entries[0]['metadata']['episode']).'; keep one file for that episode.',
                );

                continue;
            }

            $entry = $entries[0];
            $metadata = $entry['metadata'];

            Episode::query()->updateOrCreate(
                [
                    'season_number' => $metadata['season'],
                    'episode_number' => $metadata['episode'],
                ],
                [
                    'title' => $metadata['title'],
                    'filename' => $entry['filename'],
                    'disk_path' => $entry['disk_path'],
                    'subtitle_path' => $entry['subtitle_path'],
                    'is_available' => true,
                ],
            );

            $poster = $posterManager->ensure($entry['disk_path']);

            if ($poster['path'] === null) {
                $this->components->warn("Could not prepare a cover for {$entry['filename']}: {$poster['error']}");
                $posterFailures++;
            } elseif ($poster['source'] === 'existing') {
                $existingPosters++;
            } elseif ($poster['source'] === 'embedded') {
                $embeddedPosters++;
            } elseif ($poster['source'] === 'generated') {
                $generatedPosters++;
            }

            $indexed++;
        }

        if ($indexed === 0) {
            $this->components->info('No matching MP4 files found. Add your files under storage/app/private/friends and run this command again.');

            return self::SUCCESS;
        }

        $this->components->info(
            "Indexed {$indexed} actual episode file(s), reused {$existingPosters} existing cover(s), ".
            "extracted {$embeddedPosters} embedded cover(s), and generated {$generatedPosters} cover(s).",
        );

        if ($posterFailures > 0) {
            $this->components->error("Failed to prepare {$posterFailures} episode cover(s). Check the reported errors.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
