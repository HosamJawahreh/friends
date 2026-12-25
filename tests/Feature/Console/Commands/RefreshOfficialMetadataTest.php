<?php

namespace Tests\Feature\Console\Commands;

use App\Models\Movie;
use App\Models\Series;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RefreshOfficialMetadataTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_previews_then_refreshes_exact_movie_and_series_metadata(): void
    {
        Storage::fake('local');
        Http::fake([
            'www.filmohub.com/api/search/stream*' => function (Request $request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $isSeries = ($query['kind'] ?? null) === 'tv';
                $isFriends = $isSeries && ($query['q'] ?? null) === 'Friends';

                return Http::response(
                    $this->catalogEvent(
                        $isFriends ? 'Friends' : ($isSeries ? 'Sherlock' : 'Scent of a Woman'),
                        $isFriends ? 1994 : ($isSeries ? 2010 : 1992),
                        $isFriends ? 1668 : ($isSeries ? 19885 : 9475),
                        $isFriends
                            ? 'Official Friends overview.'
                            : ($isSeries ? 'Official series overview.' : 'Official movie overview.'),
                        $isFriends ? 'friends' : ($isSeries ? 'sherlock' : 'scent'),
                        $isSeries ? 'tv' : 'movie',
                    ),
                    200,
                    ['Content-Type' => 'text/event-stream'],
                );
            },
            'www.filmohub.com/api/img*' => Http::response(
                File::get(public_path('images/hero/central-perk-cafe.webp')),
                200,
                ['Content-Type' => 'image/webp'],
            ),
        ]);
        Http::preventStrayRequests();
        $movie = Movie::query()->create([
            'title' => 'Scent of a Woman (1992)',
            'description' => 'Old movie description.',
            'filename' => 'scent-of-a-woman.mp4',
            'disk_path' => 'movies/scent-of-a-woman.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);
        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
            'description' => 'Old series description.',
            'poster_path' => null,
        ]);

        $this->artisan('friends:refresh-official-metadata')
            ->assertExitCode(0)
            ->expectsOutputToContain('Dry run');

        $this->assertSame('Old movie description.', $movie->fresh()->description);
        $this->assertSame('Old series description.', $series->fresh()->description);
        Storage::disk('local')->assertMissing('movies/scent-of-a-woman.poster.webp');
        Storage::disk('local')->assertMissing('series/sherlock/poster.webp');

        $this->artisan('friends:refresh-official-metadata', ['--force' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('3 refreshed');

        $this->assertDatabaseHas('movies', [
            'id' => $movie->id,
            'description' => 'Official movie overview.',
            'poster_path' => 'movies/scent-of-a-woman.poster.webp',
        ]);
        $this->assertDatabaseHas('series', [
            'id' => $series->id,
            'description' => 'Official series overview.',
            'poster_path' => 'series/sherlock/poster.webp',
        ]);
        $this->assertDatabaseHas('series', [
            'title' => 'Friends',
            'description' => 'Official Friends overview.',
            'poster_path' => 'series/friends/poster.webp',
        ]);
        $this->assertSame(9475, $movie->fresh()->source_metadata['tmdb_id']);
        Storage::disk('local')->assertExists('movies/scent-of-a-woman.poster.webp');
        Storage::disk('local')->assertExists('series/sherlock/poster.webp');
        Storage::disk('local')->assertExists('series/friends/poster.webp');
        Http::assertSentCount(9);
    }

    public function test_command_does_not_apply_series_metadata_for_a_wrong_release_year(): void
    {
        Storage::fake('local');
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response(
                $this->catalogEvent(
                    'Sherlock',
                    2012,
                    19885,
                    'Wrong release overview.',
                    'sherlock',
                    'tv',
                ),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]);
        Http::preventStrayRequests();
        $series = Series::factory()->create([
            'title' => 'Sherlock (2010)',
            'slug' => 'sherlock-2010',
            'description' => 'Existing series overview.',
            'poster_path' => null,
        ]);

        $this->artisan('friends:refresh-official-metadata', ['--force' => true])
            ->assertFailed();

        $this->assertSame('Existing series overview.', $series->fresh()->description);
        $this->assertNull($series->fresh()->poster_path);
        Storage::disk('local')->assertMissing('series/sherlock-2010/poster.webp');
    }

    private function catalogEvent(
        string $title,
        int $year,
        int $tmdbId,
        string $description,
        string $poster,
        string $kind,
    ): string {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode([
                'title' => [
                    'title' => $title,
                    'mediaType' => $kind,
                    'releaseYear' => $year,
                    'tmdbId' => $tmdbId,
                    'overview' => $description,
                    'posterUrl' => '/api/img?p='.$poster,
                ],
                'source' => 'catalog',
            ], JSON_THROW_ON_ERROR).PHP_EOL.PHP_EOL
            .'event: done'.PHP_EOL.'data: {"total":1}'.PHP_EOL.PHP_EOL;
    }
}
