<?php

namespace Tests\Feature;

use App\Support\FilmohubSeriesProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class FilmohubSeriesProviderTest extends TestCase
{
    public function test_catalog_selects_only_matching_non_dubbed_720p_softsub_episodes(): void
    {
        config(['movie_imports.filmohub_media_hosts' => ['s3.dlofwar.top']]);
        Http::fake([
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->seriesPage(), 200),
        ]);
        Http::preventStrayRequests();

        $provider = app(FilmohubSeriesProvider::class);
        $catalog = $provider->inspect('https://www.filmohub.com/foreign/tv/sherlock');
        $resolved = $provider->resolveEpisode('https://www.filmohub.com/foreign/tv/sherlock', 1, 1);

        $this->assertSame('Sherlock', $catalog['title']);
        $this->assertSame([
            [
                'season_number' => 1,
                'episode_number' => 1,
                'title' => 'Episode 1',
                'filename' => 'Sherlock.S01E01.720p.BluRay.SoftSub.mkv',
            ],
            [
                'season_number' => 1,
                'episode_number' => 2,
                'title' => 'Episode 2',
                'filename' => 'Sherlock.S01E02.720p.BluRay.SoftSub.mkv',
            ],
        ], $catalog['episodes']);
        $this->assertSame('https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv?token=fresh', $resolved['url']);
        $this->assertSame('https://www.filmohub.com/foreign/tv/sherlock', $resolved['referer']);

        Http::assertSentCount(2);
    }

    public function test_catalog_rejects_non_filmohub_page_urls_before_network_access(): void
    {
        Http::preventStrayRequests();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Enter a valid Filmohub series page URL.');

        app(FilmohubSeriesProvider::class)->inspect('https://example.com/foreign/tv/sherlock');
    }

    private function seriesPage(): string
    {
        return '<html><body><h1>Sherlock</h1>'
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv?token=fresh')
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E01.480p.BluRay.SoftSub.mkv')
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.Duble.mkv')
            .$this->downloadLink('https://s3.dlofwar.top/series/Young.Sherlock.S01E01.720p.WEB-DL.SoftSub.mkv')
            .$this->downloadLink('https://evil.example/series/Sherlock.S01E99.720p.BluRay.SoftSub.mkv')
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E02.720p.BluRay.SoftSub.mkv')
            .'</body></html>';
    }

    private function downloadLink(string $mediaUrl): string
    {
        return '<a href="/api/cdn/go?url='.rawurlencode($mediaUrl).'">download</a>';
    }
}
