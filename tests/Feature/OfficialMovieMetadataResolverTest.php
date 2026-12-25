<?php

namespace Tests\Feature;

use App\Support\OfficialMovieMetadataResolver;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OfficialMovieMetadataResolverTest extends TestCase
{
    public function test_promotional_description_is_replaced_by_an_exact_catalog_match(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response(
                $this->catalogEvent('Scent of a Woman', 1992, 'Official catalog overview.')
                    .$this->catalogDone(),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]);
        Http::preventStrayRequests();

        $movie = app(OfficialMovieMetadataResolver::class)->enrich([
            'provider' => 'Akwam',
            'title' => 'Scent of a Woman',
            'year' => 1992,
            'description' => 'مشاهدة وتحميل فيلم مترجم جودة عالية بدون اعلانات مزعجة',
            'poster_url' => null,
        ]);

        $this->assertSame('Official catalog overview.', $movie['description']);
        $this->assertSame('https://www.filmohub.com/api/img?p=scent', $movie['poster_url']);
        $this->assertSame(9475, $movie['tmdb_id']);
        $this->assertSame(['TMDb'], $movie['metadata_sources']);
    }

    public function test_promotional_description_is_removed_when_no_exact_year_match_exists(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response(
                $this->catalogEvent('Scent of a Woman', 1993, 'Wrong year overview.')
                    .$this->catalogDone(),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]);
        Http::preventStrayRequests();

        $movie = app(OfficialMovieMetadataResolver::class)->enrich([
            'provider' => 'Akwam',
            'title' => 'Scent of a Woman',
            'year' => 1992,
            'description' => 'مشاهدة وتحميل فيلم مترجم جودة عالية',
        ]);

        $this->assertSame('', $movie['description']);
        $this->assertArrayNotHasKey('tmdb_id', $movie);
    }

    private function catalogEvent(string $title, int $year, string $description): string
    {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode([
                'title' => [
                    'title' => $title,
                    'mediaType' => 'movie',
                    'releaseYear' => $year,
                    'tmdbId' => 9475,
                    'overview' => $description,
                    'posterUrl' => '/api/img?p=scent',
                ],
                'source' => 'catalog',
            ], JSON_THROW_ON_ERROR).PHP_EOL.PHP_EOL;
    }

    private function catalogDone(): string
    {
        return 'event: done'.PHP_EOL.'data: {"total":1}'.PHP_EOL.PHP_EOL;
    }
}
