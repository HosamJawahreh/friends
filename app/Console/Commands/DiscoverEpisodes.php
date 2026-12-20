<?php

namespace App\Console\Commands;

use App\Models\Episode;
use App\Models\Series;
use App\Support\EpisodeFilename;
use App\Support\PrivatePosterManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class DiscoverEpisodes extends Command
{
    protected $signature = 'friends:discover-episodes';

    protected $description = 'Index actual MP4 episode files and generate missing posters';

    public function handle(PrivatePosterManager $posterManager): int
    {
        $disk = Storage::disk('local');
        $friendsSeries = Series::query()->where('slug', 'friends')->firstOrFail();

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

            if ($parsed === null || $parsed['season'] > 10) {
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

        $friendsSeries->episodes()->update(['is_available' => false]);
        $indexed = 0;
        $posterCounts = [
            'existing' => 0,
            'embedded' => 0,
            'frame' => 0,
            'branded' => 0,
            'failed' => 0,
        ];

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
                    'series_id' => $friendsSeries->id,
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

            $poster = $posterManager->ensure($entry['disk_path'], [
                'type' => 'episode',
                'title' => $metadata['title'],
                'season_number' => $metadata['season'],
                'episode_number' => $metadata['episode'],
            ]);

            if ($poster['error'] !== null) {
                $this->components->error("Could not generate a poster for {$entry['filename']}: {$poster['error']}");
                $posterCounts['failed']++;
            } else {
                if ($poster['warning'] !== null) {
                    $this->components->warn("Generated a fallback poster for {$entry['filename']}: {$poster['warning']}");
                }

                if ($poster['source'] !== null && isset($posterCounts[$poster['source']])) {
                    $posterCounts[$poster['source']]++;
                }
            }

            $indexed++;
        }

        if ($indexed === 0) {
            $this->components->info('No matching MP4 files found. Add your files under storage/app/private/friends and run this command again.');

            return self::SUCCESS;
        }

        $generated = $posterCounts['embedded'] + $posterCounts['frame'] + $posterCounts['branded'];
        $this->components->info(
            "Indexed {$indexed} actual episode file(s); generated {$generated} poster(s) ".
            "({$posterCounts['embedded']} embedded, {$posterCounts['frame']} video frame, ".
            "{$posterCounts['branded']} branded), reused {$posterCounts['existing']} existing poster(s).",
        );

        if ($posterCounts['failed'] > 0) {
            $this->components->error("Failed to generate {$posterCounts['failed']} poster(s).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
