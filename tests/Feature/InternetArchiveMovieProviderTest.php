<?php

namespace Tests\Feature;

use App\Support\InternetArchiveMovieProvider;
use Illuminate\Http\Client\Request;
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
                'metadata' => [
                    'mediatype' => 'movies',
                    'title' => 'Example Film 2',
                    'year' => '2019',
                    'description' => '<p>A mystery unfolds in a remote town.</p>',
                ],
                'files' => [
                    ['name' => 'Example Film 2.mp4', 'size' => '1200000000', 'height' => '720', 'length' => '01:35:00'],
                    ['name' => 'cover.jpg', 'size' => '500000', 'width' => '1600', 'height' => '900'],
                    ['name' => 'poster.jpg', 'size' => '500000', 'width' => '600', 'height' => '900'],
                    ['name' => 'Example Film 2 huge.mp4', 'size' => '2200000000', 'height' => '1080', 'length' => '01:35:00'],
                ],
            ]),
            'archive.org/download/example-film/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $provider = app(InternetArchiveMovieProvider::class);
        $results = $provider->search('Example Film');
        $this->assertCount(1, $results);
        $this->assertSame('Internet Archive', $results[0]['site']);
        $this->assertSame('A mystery unfolds in a remote town.', $results[0]['description']);
        $this->assertSame('https://archive.org/download/example-film/poster.jpg', $results[0]['poster']);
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

    public function test_resolve_accepts_files_up_to_the_same_limit_as_movie_uploads(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/metadata/size-boundary' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Size Boundary Film'],
                'files' => [
                    ['name' => 'maximum.mp4', 'size' => '2147483648', 'height' => '720', 'length' => '01:35:00'],
                    ['name' => 'over-maximum.mp4', 'size' => '2147483649', 'height' => '720', 'length' => '01:35:00'],
                ],
            ]),
        ]);

        $variants = app(InternetArchiveMovieProvider::class)
            ->resolve('https://archive.org/details/size-boundary')['variants'];

        $this->assertCount(1, $variants);
        $this->assertSame(
            'https://archive.org/download/size-boundary/maximum.mp4',
            $variants[0]['url'],
        );
    }

    public function test_search_with_a_year_keeps_related_parts_and_prioritizes_the_matching_release(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'example-film-2', 'title' => 'Example Film 2', 'mediatype' => 'movies', 'year' => '2021'],
                ['identifier' => 'example-film', 'title' => 'Example Film', 'mediatype' => 'movies', 'year' => '2019'],
            ]]]),
            'archive.org/metadata/example-film-2' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Example Film 2', 'year' => '2021'],
                'files' => [['name' => 'Example Film 2.mp4', 'size' => '1200000000', 'height' => '720', 'length' => '01:35:00']],
            ]),
            'archive.org/metadata/example-film' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Example Film', 'year' => '2019'],
                'files' => [['name' => 'Example Film.mp4', 'size' => '1200000000', 'height' => '720', 'length' => '01:35:00']],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('Example Film 2019');

        $this->assertSame(['Example Film (2019)', 'Example Film 2 (2021)'], array_column($results, 'title'));
        $this->assertNull($results[0]['poster']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'advancedsearch.php')
            && ! str_contains($request->url(), '2019'));
    }

    public function test_search_does_not_use_the_archive_item_thumbnail_as_a_movie_poster(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'preview-film', 'title' => 'Preview Film', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/preview-film' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Preview Film'],
                'files' => [
                    ['name' => 'Preview Film.mp4', 'size' => '120000000', 'length' => '01:35:00'],
                    ['name' => '__ia_thumb.jpg', 'size' => '8523'],
                ],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('Preview Film');

        $this->assertNull($results[0]['poster']);
    }

    public function test_search_omits_archive_items_that_bundle_multiple_movie_titles(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'equalizer-bundle', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/equalizer-bundle' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'The Equalizer'],
                'files' => [
                    ['name' => 'The Equalizer.mp4', 'size' => '120000000', 'length' => '01:35:00'],
                    ['name' => 'The Equalizer 2.mp4', 'size' => '120000000', 'length' => '01:35:00'],
                    ['name' => 'The Equalizer 3.mp4', 'size' => '120000000', 'length' => '01:35:00'],
                ],
            ]),
        ]);

        $this->assertSame([], app(InternetArchiveMovieProvider::class)->search('The Equalizer'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/download/'));
    }

    public function test_resolve_rejects_archive_items_that_bundle_multiple_movie_titles(): void
    {
        Http::fake([
            'archive.org/metadata/equalizer-bundle' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'The Equalizer'],
                'files' => [
                    ['name' => 'The Equalizer.mp4', 'size' => '120000000', 'length' => '01:35:00'],
                    ['name' => 'The Equalizer 2.mp4', 'size' => '120000000', 'length' => '01:35:00'],
                ],
            ]),
        ]);

        $this->expectExceptionMessage('contains multiple movie titles');
        app(InternetArchiveMovieProvider::class)->resolve('https://archive.org/details/equalizer-bundle');
    }

    public function test_search_returns_more_than_eight_playable_matches_and_ignores_title_articles(): void
    {
        Http::preventStrayRequests();
        $documents = collect(range(1, 10))->map(fn (int $number): array => [
            'identifier' => 'sample-film-'.$number,
            'title' => 'The Sample Film',
            'mediatype' => 'movies',
            'year' => '2020',
        ])->push([
            'identifier' => 'sample-film-soundtrack',
            'title' => 'The Sample Film',
            'mediatype' => 'movies',
            'year' => '2020',
        ])->all();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => $documents]]),
            'archive.org/metadata/*' => function (Request $request) {
                $identifier = basename((string) parse_url($request->url(), PHP_URL_PATH));
                preg_match('/sample-film-(\d+)/', $identifier, $number);
                $title = isset($number[1])
                    ? 'Sample Film '.$number[1]
                    : 'Sample Film';

                return Http::response([
                    'metadata' => [
                        'mediatype' => 'movies',
                        'title' => $title,
                        'description' => isset($number[1])
                            ? 'A story about a sample film.'
                            : 'Music composer by a sample artist.',
                    ],
                    'files' => [[
                        'name' => $identifier.'.mp4',
                        'size' => '120000000',
                        'height' => '720',
                        'length' => '01:35:00',
                    ], [
                        'name' => 'poster.jpg',
                        'size' => '500000',
                        'width' => '600',
                        'height' => '900',
                    ]],
                ]);
            },
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Sample Film');

        $this->assertCount(10, $results);
        $this->assertSame('Sample Film 1', $results[0]['title']);
        $this->assertSame(
            'https://archive.org/download/sample-film-1/poster.jpg',
            $results[0]['poster'],
        );
        $this->assertSame(
            array_map(fn (int $number): string => 'Sample Film '.$number, range(1, 10)),
            array_column($results, 'title'),
        );
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), 'advancedsearch.php')
                && ($query['rows'] ?? null) === '100'
                && str_contains($query['q'] ?? '', 'title:"The Sample Film"');
        });
    }

    public function test_search_uses_full_metadata_titles_for_equalizer_sequels_and_their_posters(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'equalizer-one', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-one-copy', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-two', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-three', 'title' => 'The Equalizer 3 (2023)', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-2000', 'title' => 'The Equalizer 2000 (1987)', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-vfx', 'title' => 'The Equalizer VFX Breakdown', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-trailer', 'title' => 'The Equalizer 2 Trailer', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-music', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/*' => function (Request $request) {
                $identifier = basename((string) parse_url($request->url(), PHP_URL_PATH));
                $titles = [
                    'equalizer-one' => 'The Equalizer',
                    'equalizer-one-copy' => 'The Equalizer',
                    'equalizer-two' => 'The Equalizer 2',
                    'equalizer-three' => 'The Equalizer',
                    'equalizer-2000' => 'The Equalizer 2000',
                    'equalizer-vfx' => 'The Equalizer VFX Breakdown',
                    'equalizer-trailer' => 'The Equalizer 2 Trailer',
                    'equalizer-music' => 'The Equalizer',
                ];
                $years = [
                    'equalizer-one' => '2014',
                    'equalizer-one-copy' => '2014',
                    'equalizer-two' => '2018',
                    'equalizer-three' => '2023',
                    'equalizer-2000' => '1987',
                ];

                return Http::response([
                    'metadata' => [
                        'mediatype' => 'movies',
                        'title' => $titles[$identifier],
                        'description' => $identifier === 'equalizer-music'
                            ? 'Music composer by a sample artist.'
                            : 'An action film.',
                        'year' => $years[$identifier] ?? null,
                    ],
                    'files' => [[
                        'name' => $identifier.'.mp4',
                        'size' => '120000000',
                        'height' => '720',
                        'length' => '01:35:00',
                    ], [
                        'name' => 'poster.jpg',
                        'size' => '500000',
                        'width' => '600',
                        'height' => '900',
                    ]],
                ]);
            },
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Equalizer');

        $this->assertSame(
            ['The Equalizer (2014)', 'The Equalizer 2 (2018)', 'The Equalizer 3 (2023)'],
            array_column($results, 'title'),
        );
        $this->assertSame(
            [
                'https://archive.org/download/equalizer-one/poster.jpg',
                'https://archive.org/download/equalizer-two/poster.jpg',
                'https://archive.org/download/equalizer-three/poster.jpg',
            ],
            array_column($results, 'poster'),
        );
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
