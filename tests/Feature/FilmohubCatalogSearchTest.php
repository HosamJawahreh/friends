<?php

namespace Tests\Feature;

use App\Support\FilmohubCatalogSearch;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class FilmohubCatalogSearchTest extends TestCase
{
    public function test_search_parses_only_requested_foreign_catalog_results(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response(
                $this->event([
                    'title' => [
                        'title' => 'The Blue Caftan',
                        'mediaType' => 'movie',
                        'releaseYear' => 2022,
                        'originalLanguage' => 'ar',
                        'tmdbId' => 898673,
                        'overview' => '<p>A family story.</p>',
                        'posterUrl' => '/api/img?p=blue-caftan',
                        'genres' => ['Drama'],
                    ],
                    'source' => 'catalog',
                ]).$this->event([
                    'title' => [
                        'title' => 'Persian Drama',
                        'mediaType' => 'movie',
                        'releaseYear' => 2024,
                        'originalLanguage' => 'fa',
                    ],
                    'source' => 'persian',
                ]).$this->event([
                    'title' => [
                        'title' => 'Sherlock',
                        'mediaType' => 'tv',
                        'releaseYear' => 2010,
                        'originalLanguage' => 'en',
                    ],
                    'source' => 'catalog',
                ]).$this->done(),
                200,
                ['Content-Type' => 'text/event-stream; charset=utf-8'],
            ),
        ]);
        Http::preventStrayRequests();

        $results = app(FilmohubCatalogSearch::class)->search('The Blue Caftan', 'movie');

        $this->assertCount(1, $results);
        $this->assertSame('The Blue Caftan', $results[0]['title']);
        $this->assertSame('ar', $results[0]['original_language']);
        $this->assertSame(2022, $results[0]['year']);
        $this->assertSame('https://www.filmohub.com/api/img?p=blue-caftan', $results[0]['poster_url']);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://www.filmohub.com/api/search/stream')
            && $request['kind'] === 'movie'
            && $request['region'] === 'foreign');
    }

    public function test_search_fails_explicitly_for_a_non_streaming_or_failed_response(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response('not an event stream', 200, [
                'Content-Type' => 'text/html',
            ]),
        ]);
        Http::preventStrayRequests();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Filmohub returned an unavailable or invalid search response.');

        app(FilmohubCatalogSearch::class)->search('Sherlock', 'tv');
    }

    public function test_search_rejects_an_incomplete_stream_instead_of_returning_empty_results(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response(
                $this->event([
                    'title' => [
                        'title' => 'Sherlock',
                        'mediaType' => 'tv',
                        'releaseYear' => 2010,
                        'originalLanguage' => 'en',
                    ],
                    'source' => 'catalog',
                ]),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]);
        Http::preventStrayRequests();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Filmohub search ended before results were complete. Try again later.');

        app(FilmohubCatalogSearch::class)->search('Sherlock', 'tv');
    }

    /** @param array<string, mixed> $payload */
    private function event(array $payload): string
    {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode($payload, JSON_THROW_ON_ERROR).PHP_EOL.PHP_EOL;
    }

    private function done(): string
    {
        return 'event: done'.PHP_EOL.'data: {"total":3}'.PHP_EOL.PHP_EOL;
    }
}
