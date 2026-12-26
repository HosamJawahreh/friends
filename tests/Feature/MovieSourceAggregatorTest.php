<?php

namespace Tests\Feature;

use App\Support\AkwamProvider;
use App\Support\FilmohubMovieProvider;
use App\Support\MovieImportIdentity;
use App\Support\MovieSourceAggregator;
use App\Support\MovieSourceRegistry;
use App\Support\QFilmProvider;
use RuntimeException;
use Tests\TestCase;

class MovieSourceAggregatorTest extends TestCase
{
    public function test_search_merges_duplicate_movies_and_quality_candidates(): void
    {
        $qfilm = \Mockery::mock(QFilmProvider::class);
        $qfilm->shouldReceive('providerId')->andReturn('QFilm');
        $qfilm->shouldReceive('search')->once()->with('12 Angry Men')->andReturn([$this->qfilmMatch()]);
        $akwam = \Mockery::mock(AkwamProvider::class);
        $akwam->shouldReceive('providerId')->andReturn('Akwam');
        $akwam->shouldReceive('search')->once()->with('12 Angry Men')->andReturn([$this->akwamMatch()]);
        $filmohub = \Mockery::mock(FilmohubMovieProvider::class);
        $filmohub->shouldReceive('providerId')->andReturn('Filmohub');
        $filmohub->shouldReceive('search')->once()->with('12 Angry Men')->andReturn([]);
        $aggregator = new MovieSourceAggregator(
            new MovieSourceRegistry($qfilm, $akwam, $filmohub),
            app(MovieImportIdentity::class),
        );

        $result = $aggregator->search('12 Angry Men');

        $this->assertNull($result['error']);
        $this->assertCount(1, $result['matches']);
        $this->assertSame(['720p', '480p'], array_column($result['matches'][0]['quality_options'], 'quality'));
        $this->assertSame(
            ['QFilm', 'Akwam'],
            array_column($result['matches'][0]['quality_options'][0]['candidates'], 'provider'),
        );
        $this->assertSame('480p', $result['matches'][0]['quality_options'][0]['candidates'][1]['quality']);
        $this->assertSame(
            ['Akwam', 'QFilm'],
            array_column($result['matches'][0]['quality_options'][1]['candidates'], 'provider'),
        );
        $this->assertSame('720p', $result['matches'][0]['quality_options'][1]['candidates'][1]['quality']);
    }

    public function test_search_keeps_a_successful_provider_when_another_provider_fails(): void
    {
        $qfilm = \Mockery::mock(QFilmProvider::class);
        $qfilm->shouldReceive('providerId')->andReturn('QFilm');
        $qfilm->shouldReceive('search')->once()->andThrow(new RuntimeException('Provider unavailable.'));
        $akwam = \Mockery::mock(AkwamProvider::class);
        $akwam->shouldReceive('providerId')->andReturn('Akwam');
        $akwam->shouldReceive('search')->once()->andReturn([$this->akwamMatch()]);
        $filmohub = \Mockery::mock(FilmohubMovieProvider::class);
        $filmohub->shouldReceive('providerId')->andReturn('Filmohub');
        $filmohub->shouldReceive('search')->once()->andReturn([]);
        $aggregator = new MovieSourceAggregator(
            new MovieSourceRegistry($qfilm, $akwam, $filmohub),
            app(MovieImportIdentity::class),
        );

        $result = $aggregator->search('12 Angry Men');

        $this->assertNull($result['error']);
        $this->assertCount(1, $result['matches']);
        $this->assertSame('12 Angry Men 1957', $result['matches'][0]['title']);
    }

    public function test_search_omits_matches_without_downloadable_qualities(): void
    {
        $qfilm = \Mockery::mock(QFilmProvider::class);
        $qfilm->shouldReceive('providerId')->andReturn('QFilm');
        $qfilm->shouldReceive('search')->once()->andReturn([
            $this->qfilmMatch(),
            [
                'provider' => 'QFilm',
                'title' => 'Unavailable Movie',
                'source_url' => 'https://qfilm.tv/movie/unavailable',
                'quality_options' => [],
            ],
        ]);
        $akwam = \Mockery::mock(AkwamProvider::class);
        $akwam->shouldReceive('providerId')->andReturn('Akwam');
        $akwam->shouldReceive('search')->once()->andReturn([]);
        $filmohub = \Mockery::mock(FilmohubMovieProvider::class);
        $filmohub->shouldReceive('providerId')->andReturn('Filmohub');
        $filmohub->shouldReceive('search')->once()->andReturn([]);
        $aggregator = new MovieSourceAggregator(
            new MovieSourceRegistry($qfilm, $akwam, $filmohub),
            app(MovieImportIdentity::class),
        );

        $result = $aggregator->search('12 Angry Men');

        $this->assertCount(1, $result['matches']);
        $this->assertSame('12 Angry Men 1957', $result['matches'][0]['title']);
        $this->assertNotSame([], $result['matches'][0]['quality_options']);
    }

    public function test_search_reports_an_error_when_no_movie_source_is_enabled(): void
    {
        config([
            'movie_imports.providers.qfilm_enabled' => false,
            'movie_imports.providers.akwam_enabled' => false,
            'movie_imports.providers.filmohub_enabled' => false,
        ]);
        $qfilm = \Mockery::mock(QFilmProvider::class);
        $akwam = \Mockery::mock(AkwamProvider::class);
        $filmohub = \Mockery::mock(FilmohubMovieProvider::class);
        $aggregator = new MovieSourceAggregator(
            new MovieSourceRegistry($qfilm, $akwam, $filmohub),
            app(MovieImportIdentity::class),
        );

        $result = $aggregator->search('12 Angry Men');

        $this->assertSame([], $result['matches']);
        $this->assertSame('Movie search could not be completed. Try again later.', $result['error']);
    }

    public function test_search_keeps_filmohub_language_on_its_download_candidate(): void
    {
        $qfilm = \Mockery::mock(QFilmProvider::class);
        $qfilm->shouldReceive('providerId')->andReturn('QFilm');
        $qfilm->shouldReceive('search')->once()->andReturn([]);
        $akwam = \Mockery::mock(AkwamProvider::class);
        $akwam->shouldReceive('providerId')->andReturn('Akwam');
        $akwam->shouldReceive('search')->once()->andReturn([]);
        $filmohub = \Mockery::mock(FilmohubMovieProvider::class);
        $filmohub->shouldReceive('providerId')->andReturn('Filmohub');
        $filmohub->shouldReceive('search')->once()->andReturn([[
            'provider' => 'Filmohub',
            'title' => 'The Blue Caftan',
            'year' => 2022,
            'original_language' => 'ar',
            'source_url' => 'https://www.filmohub.com/foreign/movie/the-blue-caftan',
            'quality_options' => [[
                'quality' => '1080p',
                'displayed_size' => '',
                'download_page_url' => 'https://www.filmohub.com/foreign/movie/the-blue-caftan',
            ]],
        ]]);
        $aggregator = new MovieSourceAggregator(
            new MovieSourceRegistry($qfilm, $akwam, $filmohub),
            app(MovieImportIdentity::class),
        );

        $result = $aggregator->search('The Blue Caftan');

        $this->assertSame(
            'ar',
            $result['matches'][0]['quality_options'][0]['candidates'][0]['original_language'],
        );
    }

    /** @return array<string, mixed> */
    private function qfilmMatch(): array
    {
        return [
            'provider' => 'QFilm',
            'title' => '12 Angry Men 1957',
            'year' => 1957,
            'source_url' => 'https://qfilm.tv/movie/fixture',
            'quality_options' => [[
                'quality' => '720p',
                'displayed_size' => '1.2 GB',
                'download_page_url' => 'https://qfilm.tv/download/movie/fixture',
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function akwamMatch(): array
    {
        return [
            'provider' => 'Akwam',
            'title' => '12 Angry Men 1957',
            'year' => 1957,
            'source_url' => 'https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/',
            'quality_options' => [[
                'quality' => '480p',
                'displayed_size' => '',
                'download_page_url' => 'https://mp4plus.cyou/embed-m9hv8jz8rse7.html',
            ]],
        ];
    }
}
