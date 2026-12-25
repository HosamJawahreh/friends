<?php

namespace Tests\Feature;

use App\Support\FilmohubSeriesProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class FilmohubSeriesProviderTest extends TestCase
{
    public function test_catalog_selects_matching_non_dubbed_720p_subtitle_episodes_from_all_seasons(): void
    {
        config(['movie_imports.filmohub_media_hosts' => ['s3.dlofwar.top', 's4.avadl.top']]);
        Http::fake([
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->seriesPage(), 200),
        ]);
        Http::preventStrayRequests();

        $provider = app(FilmohubSeriesProvider::class);
        $catalog = $provider->inspect('https://www.filmohub.com/foreign/tv/sherlock');
        $resolved = $provider->resolveEpisode('https://www.filmohub.com/foreign/tv/sherlock', 1, 1);
        $resolvedSecondSeason = $provider->resolveEpisode('https://www.filmohub.com/foreign/tv/sherlock', 2, 1);
        $resolvedSecondSeasonEpisodeTwo = $provider->resolveEpisode('https://www.filmohub.com/foreign/tv/sherlock', 2, 2);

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
            [
                'season_number' => 2,
                'episode_number' => 1,
                'title' => 'Episode 1',
                'filename' => 'Sherlock.S02E01.720p.BluRay.SoftSub.mkv',
            ],
            [
                'season_number' => 2,
                'episode_number' => 2,
                'title' => 'Episode 2',
                'filename' => 'Sherlock.S02E02.720p.BluRay.ShAaNiG.mkv',
            ],
        ], $catalog['episodes']);
        $this->assertSame('https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv?token=fresh', $resolved['url']);
        $this->assertSame('https://www.filmohub.com/foreign/tv/sherlock', $resolved['referer']);
        $this->assertSame('https://s3.dlofwar.top/series/Sherlock.S02E01.720p.BluRay.SoftSub.mkv?token=from-flight', $resolvedSecondSeason['url']);
        $this->assertSame('https://s4.avadl.top/series/Sherlock.S02E02.720p.BluRay.ShAaNiG.mkv?token=from-flight', $resolvedSecondSeasonEpisodeTwo['url']);

        Http::assertSentCount(4);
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
        $seasonEpisodes = json_encode([
            [
                'label' => '720p · Persian Subtitles',
                'url' => 'https://s3.dlofwar.top/series/Sherlock.S02E01.720p.BluRay.SoftSub.mkv?token=from-flight',
                'season' => 2,
                'episode' => 1,
            ],
            [
                'label' => '720p · Persian Subtitles',
                'url' => 'https://s4.avadl.top/series/Sherlock.S02E02.720p.BluRay.ShAaNiG.mkv?token=from-flight',
                'season' => 2,
                'episode' => 2,
            ],
            [
                'label' => '720p · Persian Dub',
                'url' => 'https://s3.dlofwar.top/series/Sherlock.S02E03.720p.BluRay.Duble.mkv?token=from-flight',
                'season' => 2,
                'episode' => 3,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $flightPayload = json_encode([1, $seasonEpisodes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return '<html><body><h1>Sherlock</h1>'
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv?token=fresh')
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E01.480p.BluRay.SoftSub.mkv')
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.Duble.mkv')
            .$this->downloadLink('https://s3.dlofwar.top/series/Young.Sherlock.S01E01.720p.WEB-DL.SoftSub.mkv')
            .$this->downloadLink('https://evil.example/series/Sherlock.S01E99.720p.BluRay.SoftSub.mkv')
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E02.720p.BluRay.SoftSub.mkv')
            .'<script>self.__next_f.push('.$flightPayload.');</script></body></html>';
    }

    private function downloadLink(string $mediaUrl): string
    {
        return '<a href="/api/cdn/go?url='.rawurlencode($mediaUrl).'">download</a>';
    }
}
