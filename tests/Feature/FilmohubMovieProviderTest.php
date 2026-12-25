<?php

namespace Tests\Feature;

use App\Support\FilmohubMovieProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FilmohubMovieProviderTest extends TestCase
{
    public function test_search_returns_only_verified_softsub_qualities_with_catalog_language(): void
    {
        config(['movie_imports.filmohub_media_hosts' => ['s1.dlofwar.top']]);
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response($this->searchEvent(), 200, [
                'Content-Type' => 'text/event-stream',
            ]),
            'www.filmohub.com/foreign/movie/12-angry-men' => Http::response(
                '<html><body><h1>12 Angry Men</h1>'
                    .$this->downloadLink('https://s1.dlofwar.top/12.Angry.Men.1957.1080p.BluRay.SoftSub.mkv')
                    .$this->downloadLink('https://s1.dlofwar.top/12.Angry.Men.1957.720p.BluRay.HardSub.mkv')
                    .$this->downloadLink('https://s1.dlofwar.top/12.Angry.Men.1957.480p.Dubbed.SoftSub.mp4')
                    .$this->downloadLink('https://evil.example/12.Angry.Men.1957.2160p.SoftSub.mkv')
                    .'</body></html>',
                200,
            ),
            'v3-cinemeta.strem.io/*' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();

        $results = app(FilmohubMovieProvider::class)->search('12 Angry Men');

        $this->assertCount(1, $results);
        $this->assertSame('Filmohub', $results[0]['provider']);
        $this->assertSame('en', $results[0]['original_language']);
        $this->assertSame(
            ['1080p'],
            array_column($results[0]['quality_options'], 'quality'),
        );
        $this->assertSame(
            'https://www.filmohub.com/foreign/movie/12-angry-men',
            $results[0]['quality_options'][0]['download_page_url'],
        );
    }

    private function searchEvent(): string
    {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode([
                'title' => [
                    'title' => '12 Angry Men',
                    'mediaType' => 'movie',
                    'releaseYear' => 1957,
                    'originalLanguage' => 'en',
                    'tmdbId' => 389,
                    'overview' => 'A jury deliberates.',
                    'posterUrl' => '/api/img?p=12-angry-men',
                    'genres' => ['Drama'],
                ],
                'source' => 'catalog',
            ], JSON_THROW_ON_ERROR).PHP_EOL.PHP_EOL
            .'event: done'.PHP_EOL.'data: {"total":1}'.PHP_EOL.PHP_EOL;
    }

    private function downloadLink(string $mediaUrl): string
    {
        return '<a href="/api/cdn/go?url='.rawurlencode($mediaUrl).'">download</a>';
    }
}
