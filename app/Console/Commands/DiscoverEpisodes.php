<?php

namespace App\Console\Commands;

use App\Models\Episode;
use App\Support\EpisodeFilename;
use App\Support\EpisodePosterGenerator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;

class DiscoverEpisodes extends Command
{
    protected $signature = 'friends:discover-episodes';

    protected $description = 'Index actual MP4 files and generate private episode covers';

    public function handle(EpisodePosterGenerator $posterGenerator): int
    {
        $root = storage_path('app/private/friends');
        $ffmpegBinary = (new ExecutableFinder)->find('ffmpeg');

        for ($season = 1; $season <= 10; $season++) {
            File::ensureDirectoryExists($root.DIRECTORY_SEPARATOR.sprintf('Season %02d', $season));
        }

        $matches = [];

        foreach (File::allFiles($root) as $file) {
            if (strtolower($file->getExtension()) !== 'mp4') {
                continue;
            }

            $parsed = EpisodeFilename::parse($file->getFilename());

            if ($parsed === null) {
                $this->components->warn("Skipped unrecognized filename: {$file->getFilename()}");

                continue;
            }

            $key = $parsed['season'].':'.$parsed['episode'];
            $relativePath = 'friends/'.str_replace(
                DIRECTORY_SEPARATOR,
                '/',
                ltrim(substr($file->getPathname(), strlen($root)), DIRECTORY_SEPARATOR),
            );
            $basePath = $file->getPath().DIRECTORY_SEPARATOR.$file->getBasename('.'.$file->getExtension());
            $subtitlePath = null;

            foreach (['vtt', 'srt'] as $extension) {
                if (File::isFile($basePath.'.'.$extension)) {
                    $subtitlePath = 'friends/'.str_replace(
                        DIRECTORY_SEPARATOR,
                        '/',
                        ltrim(substr($basePath.'.'.$extension, strlen($root)), DIRECTORY_SEPARATOR),
                    );

                    break;
                }
            }

            $matches[$key][] = [
                'metadata' => $parsed,
                'filename' => $file->getFilename(),
                'disk_path' => $relativePath,
                'subtitle_path' => $subtitlePath,
                'video_path' => $file->getPathname(),
                'poster_path' => $basePath.'.poster.webp',
            ];
        }

        Episode::query()->update(['is_available' => false]);
        $indexed = 0;
        $generatedPosters = 0;
        $posterFailures = 0;
        $ffmpegMissing = false;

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

            if (! File::isFile($entry['poster_path'])) {
                if ($ffmpegBinary === null) {
                    $ffmpegMissing = true;
                    $posterFailures++;
                } else {
                    $error = $posterGenerator->generate(
                        $ffmpegBinary,
                        $entry['video_path'],
                        $entry['poster_path'],
                    );

                    if ($error !== null) {
                        $this->components->warn("Could not generate a cover for {$entry['filename']}: {$error}");
                        $posterFailures++;
                    } else {
                        $generatedPosters++;
                    }
                }
            }

            $indexed++;
        }

        if ($indexed === 0) {
            $this->components->info('No matching MP4 files found. Add your files under storage/app/private/friends and run this command again.');

            return self::SUCCESS;
        }

        $this->components->info("Indexed {$indexed} actual episode file(s) and generated {$generatedPosters} new cover(s).");

        if ($posterFailures > 0) {
            if ($ffmpegMissing) {
                $this->components->error(
                    "{$posterFailures} cover(s) could not be generated because FFmpeg is unavailable. Install FFmpeg or add the private .poster.webp files, then run discovery again.",
                );
            } else {
                $this->components->error("Failed to generate {$posterFailures} episode cover(s).");
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
