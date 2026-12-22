<?php

namespace Tests\Feature;

use App\Support\InternetArchiveMovieProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InternetArchiveMovieProviderTest extends TestCase
{
    public function test_official_api_returns_movie_candidates_and_mp4_variants_under_limit(): void
    {
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'example-film', 'title' => 'Example Film 2'],
                ['identifier' => 'unrelated', 'title' => 'Another Film'],
            ]]]),
            'archive.org/metadata/example-film' => Http::response(['files' => [
                ['name' => 'Example Film 2.mp4', 'size' => '1200000000', 'height' => '720'],
                ['name' => 'Example Film 2 huge.mp4', 'size' => '2100000000', 'height' => '1080'],
            ]]),
        ]);

        $provider = app(InternetArchiveMovieProvider::class);
        $results = $provider->search('Example Film');
        $this->assertCount(1, $results);
        $this->assertSame('Internet Archive', $results[0]['site']);
        $variants = $provider->resolve($results[0]['url'])['variants'];
        $this->assertCount(1, $variants);
        $this->assertSame('https://archive.org/download/example-film/Example%20Film%202.mp4', $variants[0]['url']);
    }

    public function test_api_access_denial_is_reported_as_blocked(): void
    {
        Http::fake(['archive.org/advancedsearch.php*' => Http::response([], 403)]);

        $this->expectExceptionMessage('ACCESS_BLOCKED');
        app(InternetArchiveMovieProvider::class)->search('Example Film');
    }
}
