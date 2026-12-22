<?php

namespace Tests\Feature;

use App\Support\InternetArchiveMovieProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InternetArchiveMovieProviderTest extends TestCase
{
    public function test_official_api_returns_movie_candidates_and_mp4_variants_under_limit(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'example-film', 'title' => 'Example Film 2', 'mediatype' => 'movies', 'year' => '2019'],
                ['identifier' => 'unrelated', 'title' => 'Another Film'],
            ]]]),
            'archive.org/metadata/example-film' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Example Film 2', 'year' => '2019'],
                'files' => [
                    ['name' => 'Example Film 2.mp4', 'size' => '1200000000', 'height' => '720', 'length' => '01:35:00'],
                    ['name' => 'Example Film 2 huge.mp4', 'size' => '2100000000', 'height' => '1080', 'length' => '01:35:00'],
                ],
            ]),
            'archive.org/download/example-film/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $provider = app(InternetArchiveMovieProvider::class);
        $results = $provider->search('Example Film');
        $this->assertCount(1, $results);
        $this->assertSame('Internet Archive', $results[0]['site']);
        $variants = $provider->resolve($results[0]['url'])['variants'];
        $this->assertCount(1, $variants);
        $this->assertSame('https://archive.org/download/example-film/Example%20Film%202.mp4', $variants[0]['url']);
        $this->assertSame(5700.0, $variants[0]['duration']);
    }

    public function test_api_access_denial_is_reported_as_blocked(): void
    {
        Http::fake(['archive.org/advancedsearch.php*' => Http::response([], 403)]);

        $this->expectExceptionMessage('ACCESS_BLOCKED');
        app(InternetArchiveMovieProvider::class)->search('Example Film');
    }

    public function test_joker_2019_related_archive_items_are_not_offered_as_full_films(): void
    {
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'joker-featurette', 'title' => 'Joker (2019) Featurette', 'mediatype' => 'movies', 'year' => '2019'],
                ['identifier' => 'joker-footage', 'title' => 'Joker 2019 Entrance Test Footage', 'mediatype' => 'movies', 'year' => '2019'],
                ['identifier' => 'joker-image', 'title' => 'Joker (2019)', 'mediatype' => 'image', 'year' => '2019'],
                ['identifier' => 'joker-short', 'title' => 'Joker (2019)', 'mediatype' => 'movies', 'year' => '2019'],
            ]]]),
            'archive.org/metadata/joker-short' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Joker (2019)', 'year' => '2019'],
                'files' => [
                    ['name' => 'Joker 2019.mp4', 'size' => '150000000', 'length' => '00:04:20'],
                    ['name' => 'Joker 2019.jpg', 'size' => '120000'],
                ],
            ]),
        ]);

        $this->assertSame([], app(InternetArchiveMovieProvider::class)->search('Joker 2019'));
        Http::assertSentCount(2);
    }
}
