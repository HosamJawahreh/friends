<?php

namespace App\Console\Commands;

use App\Models\Episode;
use App\Models\Movie;
use App\Support\PrivatePosterManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

#[Signature('friends:generate-posters {--force : Refresh existing posters where possible}')]
#[Description('Generate or refresh private posters for available episodes and movies')]
class GeneratePosters extends Command
{
    public function handle(PrivatePosterManager $posterManager): int
    {
        $force = (bool) $this->option('force');
        $counts = [
            'existing' => 0,
            'embedded' => 0,
            'frame' => 0,
            'branded' => 0,
            'failed' => 0,
        ];

        Episode::query()
            ->where('is_available', true)
            ->chunkById(100, function (Collection $episodes) use ($posterManager, &$counts, $force): void {
                foreach ($episodes as $episode) {
                    $result = $posterManager->ensure($episode->disk_path, [
                        'type' => 'episode',
                        'title' => $episode->title,
                        'season_number' => $episode->season_number,
                        'episode_number' => $episode->episode_number,
                    ], $force);

                    $this->recordResult($episode->filename, $result, $counts);
                }
            });

        Movie::query()
            ->where('is_available', true)
            ->chunkById(100, function (Collection $movies) use ($posterManager, &$counts, $force): void {
                foreach ($movies as $movie) {
                    $result = $posterManager->ensure($movie->disk_path, [
                        'type' => 'movie',
                        'title' => $movie->title,
                    ], $force);

                    $this->recordResult($movie->filename, $result, $counts);
                }
            });

        $generated = $counts['embedded'] + $counts['frame'] + $counts['branded'];
        $this->components->info(
            "Generated {$generated} new poster(s) ({$counts['embedded']} embedded, {$counts['frame']} video frame, ".
            "{$counts['branded']} branded); reused {$counts['existing']} existing poster(s).",
        );

        if ($counts['failed'] > 0) {
            $this->components->error("Failed to generate {$counts['failed']} poster(s).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{path: string|null, source: 'existing'|'embedded'|'frame'|'branded'|null, error: string|null, warning: string|null}  $result
     * @param  array{existing: int, embedded: int, frame: int, branded: int, failed: int}  $counts
     */
    private function recordResult(string $filename, array $result, array &$counts): void
    {
        if ($result['error'] !== null) {
            $counts['failed']++;
            $this->components->error("Could not generate a poster for {$filename}: {$result['error']}");

            return;
        }

        if ($result['warning'] !== null) {
            $this->components->warn("Poster note for {$filename}: {$result['warning']}");
        }

        if ($result['source'] === null) {
            throw new LogicException("Poster generation returned no source for {$filename}.");
        }

        $counts[$result['source']]++;
    }
}
