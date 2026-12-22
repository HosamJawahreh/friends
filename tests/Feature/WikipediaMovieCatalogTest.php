<?php

namespace Tests\Feature;

use App\Support\WikipediaMovieCatalog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WikipediaMovieCatalogTest extends TestCase
{
    public function test_search_returns_only_matching_feature_films_with_release_years_descriptions_and_posters(): void
    {
        config(['cache.default' => 'array']);
        Cache::put('movie-metadata:v3:'.hash('sha256', 'the equalizer|'), [], now()->addHour());
        Http::preventStrayRequests();
        Http::fake(['en.wikipedia.org/w/api.php*' => function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            if (($query['generator'] ?? null) === 'search') {
                return Http::response(['query' => ['pages' => [
                    ['title' => 'The Equalizer (film)', 'extract' => 'The Equalizer is a 2014 American action film directed by Antoine Fuqua. A man protects a young woman.'],
                    ['title' => 'The Equalizer 2', 'extract' => 'The Equalizer 2 is a 2018 American action film directed by Antoine Fuqua. It continues the story.'],
                    ['title' => 'The Equalizer 3', 'extract' => 'The Equalizer 3 is a 2023 American action film directed by Antoine Fuqua. It concludes the trilogy.'],
                    ['title' => 'The Equalizer', 'extract' => 'The Equalizer is an American multimedia franchise.'],
                    ['title' => 'The Equalizer (soundtrack)', 'extract' => 'The Equalizer is a 2014 film soundtrack.'],
                    ['title' => 'Equalizer 2000', 'extract' => 'Equalizer 2000 is a 1987 American action film.'],
                ]]]);
            }
            if (($query['prop'] ?? null) === 'images') {
                return Http::response(['query' => ['pages' => [
                    ['title' => 'The Equalizer (film)', 'images' => [
                        ['title' => 'File:The Equalizer 2 poster.jpg'],
                        ['title' => 'File:The Equalizer poster.jpg'],
                    ]],
                    ['title' => 'The Equalizer 2', 'images' => [['title' => 'File:The Equalizer 2 poster.jpg']]],
                    ['title' => 'The Equalizer 3', 'images' => [['title' => 'File:The Equalizer 3 poster.jpg']]],
                ]]]);
            }

            return Http::response(['query' => ['pages' => [
                ['title' => 'File:The Equalizer poster.jpg', 'imageinfo' => [['width' => 220, 'height' => 326, 'url' => 'https://upload.wikimedia.org/one.jpg']]],
                ['title' => 'File:The Equalizer 2 poster.jpg', 'imageinfo' => [['width' => 259, 'height' => 383, 'url' => 'https://upload.wikimedia.org/two.jpg']]],
                ['title' => 'File:The Equalizer 3 poster.jpg', 'imageinfo' => [['width' => 259, 'height' => 383, 'url' => 'https://upload.wikimedia.org/three.jpg']]],
            ]]]);
        }]);

        $movies = app(WikipediaMovieCatalog::class)->search('The Equalizer');

        $this->assertSame(['The Equalizer (2014)', 'The Equalizer 2 (2018)', 'The Equalizer 3 (2023)'], array_column($movies, 'title'));
        $this->assertSame(['https://upload.wikimedia.org/one.jpg', 'https://upload.wikimedia.org/two.jpg', 'https://upload.wikimedia.org/three.jpg'], array_column($movies, 'poster'));
        $this->assertStringContainsString('directed by Antoine Fuqua', $movies[0]['description']);
        $this->assertSame(['The Equalizer 2 (2018)'], array_column(app(WikipediaMovieCatalog::class)->search('The Equalizer 2018'), 'title'));
    }
}
