<?php

namespace Tests\Feature;

use App\Support\InternetArchiveMovieProvider;
use Illuminate\Http\Client\ConnectionException;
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
                    ['name' => 'Example Film 2.mp4', 'format' => 'MPEG4', 'size' => '1200000000', 'height' => '720', 'length' => '01:35:00'],
                    ['name' => 'cover.jpg', 'size' => '500000', 'width' => '1600', 'height' => '900'],
                    ['name' => 'poster.jpg', 'size' => '500000', 'width' => '600', 'height' => '900'],
                    ['name' => 'Example Film 2 huge.mp4', 'size' => '2200000000', 'height' => '1080', 'length' => '01:35:00'],
                ],
            ]),
            'archive.org/download/example-film/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
            'archive.org/services/img/example-film' => Http::response($this->validThumbnail(), 200, ['Content-Type' => 'image/png']),
        ]);

        $provider = app(InternetArchiveMovieProvider::class);
        $results = $provider->search('Example Film');
        $this->assertCount(1, $results);
        $this->assertSame('Internet Archive', $results[0]['site']);
        $this->assertSame('A mystery unfolds in a remote town.', $results[0]['description']);
        $this->assertSame('https://archive.org/services/img/example-film', $results[0]['poster']);
        $variants = $provider->resolve($results[0]['url'])['variants'];
        $this->assertCount(1, $variants);
        $this->assertSame('https://archive.org/download/example-film/Example%20Film%202.mp4', $variants[0]['url']);
        $this->assertSame(5700.0, $variants[0]['duration']);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), 'advancedsearch.php')
                && ($query['q'] ?? null) === 'title:"Example Film" AND mediatype:movies'
                && in_array('identifier', $query['fl'] ?? [], true)
                && in_array('title', $query['fl'] ?? [], true)
                && in_array('year', $query['fl'] ?? [], true)
                && in_array('description', $query['fl'] ?? [], true)
                && in_array('mediatype', $query['fl'] ?? [], true)
                && in_array('collection', $query['fl'] ?? [], true)
                && in_array('licenseurl', $query['fl'] ?? [], true);
        });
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

    public function test_resolve_rejects_archive_items_that_have_no_playable_video(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/metadata/audio-only-item' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Audio Only Item'],
                'files' => [[
                    'name' => 'Audio Only Item.mp4',
                    'format' => 'MP3 Audio',
                    'size' => '120000000',
                    'length' => '01:35:00',
                ]],
            ]),
        ]);

        $this->expectExceptionMessage('does not contain a playable feature film');
        app(InternetArchiveMovieProvider::class)->resolve('https://archive.org/details/audio-only-item');
    }

    public function test_search_for_an_equalizer_sequel_and_year_excludes_other_releases(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'equalizer-one', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-two', 'title' => 'The Equalizer 2', 'mediatype' => 'movies'],
                ['identifier' => 'equalizer-three', 'title' => 'The Equalizer 3', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/*' => function (Request $request) {
                $identifier = basename((string) parse_url($request->url(), PHP_URL_PATH));
                $movie = match ($identifier) {
                    'equalizer-two' => ['title' => 'The Equalizer 2', 'file' => 'The Equalizer 2.mp4'],
                    'equalizer-three' => ['title' => 'The Equalizer 3', 'file' => 'The Equalizer 3.mp4'],
                    default => ['title' => 'The Equalizer', 'file' => 'The Equalizer.mp4'],
                };
                $year = match ($identifier) {
                    'equalizer-two' => '2018',
                    'equalizer-three' => '2023',
                    default => '2014',
                };

                return Http::response([
                    'metadata' => [
                        'mediatype' => 'movies',
                        'title' => $movie['title'],
                        'year' => $year,
                    ],
                    'files' => [[
                        'name' => $movie['file'],
                        'format' => 'MPEG4',
                        'size' => '120000000',
                        'length' => '01:35:00',
                    ]],
                ]);
            },
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
            'archive.org/services/img/*' => Http::response($this->validThumbnail(), 200, ['Content-Type' => 'image/png']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Equalizer 2 2018');

        $this->assertSame(['The Equalizer 2 (2018)'], array_column($results, 'title'));
        $this->assertSame(
            ['https://archive.org/services/img/equalizer-two'],
            array_column($results, 'poster'),
        );
    }

    public function test_search_with_a_year_only_returns_the_matching_release(): void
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

        $this->assertSame(['Example Film (2019)'], array_column($results, 'title'));
        $this->assertNull($results[0]['poster']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'advancedsearch.php')
            && ! str_contains($request->url(), '2019'));
    }

    public function test_search_uses_the_verified_thumbnail_for_the_matching_archive_identifier(): void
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
            'archive.org/services/img/preview-film' => Http::response($this->validThumbnail(), 200, ['Content-Type' => 'image/png']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('Preview Film');

        $this->assertSame('https://archive.org/services/img/preview-film', $results[0]['poster']);
    }

    public function test_search_keeps_a_verified_movie_without_an_unavailable_poster(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'posterless-film', 'title' => 'Posterless Film', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/posterless-film' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Posterless Film'],
                'files' => [[
                    'name' => 'Posterless Film.mp4',
                    'format' => 'MPEG4',
                    'size' => '120000000',
                    'length' => '01:35:00',
                ]],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
            'archive.org/services/img/posterless-film' => Http::response('', 404),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('Posterless Film');

        $this->assertCount(1, $results);
        $this->assertNull($results[0]['poster']);
    }

    public function test_search_rejects_a_poster_response_that_is_not_a_valid_image(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'broken-artwork-film', 'title' => 'Broken Artwork Film', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/broken-artwork-film' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Broken Artwork Film'],
                'files' => [[
                    'name' => 'Broken Artwork Film.mp4',
                    'format' => 'MPEG4',
                    'size' => '120000000',
                    'length' => '01:35:00',
                ]],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
            'archive.org/services/img/broken-artwork-film' => Http::response('not image bytes', 200, ['Content-Type' => 'image/png']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('Broken Artwork Film');

        $this->assertCount(1, $results);
        $this->assertNull($results[0]['poster']);
    }

    public function test_archive_video_thumbnail_is_not_presented_as_a_movie_poster(): void
    {
        $image = imagecreatetruecolor(600, 300);
        ob_start();
        imagepng($image);
        $landscape = ob_get_clean();
        imagedestroy($image);

        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'sample-film', 'title' => 'Sample Film', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/sample-film' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Sample Film', 'description' => 'This is a file. Download the video from Internet Archive.'],
                'files' => [['name' => 'Sample Film.mp4', 'size' => '120000000', 'length' => '01:35:00']],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
            'archive.org/services/img/sample-film' => Http::response($landscape, 200, ['Content-Type' => 'image/png']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('Sample Film');

        $this->assertCount(1, $results);
        $this->assertNull($results[0]['poster']);
        $this->assertSame('', $results[0]['description']);
    }

    public function test_search_rejects_an_equalizer_result_that_contains_music_composer_content(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'equalizer-composer', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/equalizer-composer' => Http::response([
                'metadata' => [
                    'mediatype' => 'movies',
                    'title' => 'The Equalizer',
                    'description' => 'Music composer by an independent artist.',
                ],
                'files' => [[
                    'name' => 'The Equalizer.mp4',
                    'format' => 'MPEG4',
                    'size' => '120000000',
                    'length' => '01:35:00',
                ]],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
            'archive.org/services/img/*' => Http::response($this->validThumbnail(), 200, ['Content-Type' => 'image/png']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Equalizer');

        $this->assertSame([], $results);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/download/'));
    }

    public function test_search_rejects_movie_items_without_a_playable_video_file(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'equalizer-audio', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/equalizer-audio' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'The Equalizer'],
                'files' => [[
                    'name' => 'The Equalizer.mp4',
                    'format' => 'MP3 Audio',
                    'size' => '120000000',
                    'length' => '01:35:00',
                ]],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Equalizer');

        $this->assertSame([], $results);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/download/'));
    }

    public function test_search_rejects_archive_records_whose_full_metadata_title_does_not_match(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'unrelated-equalizer', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/unrelated-equalizer' => Http::response([
                'metadata' => ['mediatype' => 'movies', 'title' => 'Composer biography'],
                'files' => [[
                    'name' => 'The Equalizer.mp4',
                    'format' => 'MPEG4',
                    'size' => '120000000',
                    'length' => '01:35:00',
                ]],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Equalizer');

        $this->assertSame([], $results);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/download/'));
    }

    public function test_search_rejects_items_whose_full_metadata_is_not_classified_as_movies(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'equalizer-audio-metadata', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/equalizer-audio-metadata' => Http::response([
                'metadata' => ['mediatype' => 'audio', 'title' => 'The Equalizer'],
                'files' => [[
                    'name' => 'The Equalizer.mp4',
                    'format' => 'MPEG4',
                    'size' => '120000000',
                    'length' => '01:35:00',
                ]],
            ]),
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Equalizer');

        $this->assertSame([], $results);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/download/'));
    }

    public function test_search_returns_each_movie_file_from_a_multi_movie_archive_item(): void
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
            'archive.org/download/*' => Http::response('', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Equalizer');

        $this->assertSame(
            ['The Equalizer', 'The Equalizer 2', 'The Equalizer 3'],
            array_column($results, 'title'),
        );
        $this->assertSame([
            'https://archive.org/download/equalizer-bundle/The%20Equalizer.mp4',
            'https://archive.org/download/equalizer-bundle/The%20Equalizer%202.mp4',
            'https://archive.org/download/equalizer-bundle/The%20Equalizer%203.mp4',
        ], array_column($results, 'url'));
        $this->assertSame([null, null, null], array_column($results, 'poster'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/services/img/'));
    }

    public function test_search_classifies_the_five_reported_archive_items_by_video_file(): void
    {
        Http::preventStrayRequests();
        $documents = [
            ['identifier' => 'the-equalizer_202310', 'title' => 'The Equalizer', 'mediatype' => 'movies', 'date' => '2023-10-01'],
            ['identifier' => 'the-equalizer_202407', 'title' => 'The Equalizer', 'mediatype' => 'movies', 'date' => '2024-07-01'],
            ['identifier' => 'the-equalizer-3_20261108', 'title' => 'The Equalizer 3', 'mediatype' => 'movies', 'date' => '2026-11-08'],
            ['identifier' => 'the-equalizer-3-2023_202601', 'title' => 'The Equalizer 3', 'mediatype' => 'movies', 'date' => '2026-01-01'],
            ['identifier' => 'opening-logos-the-equalizer-dvs', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
        ];
        $items = [
            'the-equalizer_202310' => [
                'metadata' => ['mediatype' => 'movies', 'title' => 'The Equalizer', 'description' => 'this is a file'],
                'files' => [
                    ['name' => 'The Equalizer.ia.mp4', 'format' => 'MPEG4', 'size' => '920840705', 'height' => '720', 'length' => '7923'],
                    ['name' => 'The Equalizer.mp4', 'format' => 'MPEG4', 'size' => '920840705', 'height' => '720', 'length' => '7923'],
                ],
            ],
            'the-equalizer_202407' => [
                'metadata' => [
                    'mediatype' => 'movies',
                    'title' => 'The Equalizer',
                    'description' => 'Music compuser by Maher Elghamry',
                ],
                'files' => [[
                    'name' => 'The Equalizer.mp4',
                    'format' => 'MPEG4',
                    'size' => '920840705',
                    'length' => '7373',
                ]],
            ],
            'the-equalizer-3_20261108' => [
                'metadata' => [
                    'mediatype' => 'movies',
                    'title' => 'The Equalizer 3',
                    'description' => 'A collection containing three complete movies.',
                ],
                'files' => [
                    ['name' => 'The equalizer.mp4', 'format' => 'MPEG4', 'size' => '920840705', 'height' => '720', 'length' => '7923'],
                    ['name' => 'The Equalizer 2.mp4', 'format' => 'MPEG4', 'size' => '920840705', 'height' => '720', 'length' => '7272'],
                    ['name' => 'The Equalizer 3.mp4', 'format' => 'MPEG4', 'size' => '920840705', 'height' => '720', 'length' => '6537'],
                ],
            ],
            'the-equalizer-3-2023_202601' => [
                'metadata' => [
                    'mediatype' => 'movies',
                    'title' => 'The Equalizer 3',
                    'description' => 'Robert McCall returns to Italy and protects a local community.',
                ],
                'files' => [[
                    'name' => 'The_Equalizer_3_(2023)_(Fzmovie.co.za).mkv',
                    'format' => 'Matroska',
                    'size' => '1200000000',
                    'height' => '720',
                    'length' => '6537',
                ]],
            ],
            'opening-logos-the-equalizer-dvs' => [
                'metadata' => [
                    'mediatype' => 'movies',
                    'title' => 'The Equalizer',
                    'description' => 'Opening logos for The Equalizer DVS.',
                ],
                'files' => [[
                    'name' => 'Opening Logos The Equalizer DVS.mp4',
                    'format' => 'MPEG4',
                    'size' => '50000000',
                    'length' => '64',
                ]],
            ],
        ];
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => $documents]]),
            'archive.org/metadata/*' => function (Request $request) use ($items) {
                $identifier = basename((string) parse_url($request->url(), PHP_URL_PATH));

                return Http::response($items[$identifier] ?? []);
            },
            'archive.org/download/*' => function (Request $request) {
                $contentType = str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '.mkv')
                    ? 'video/x-matroska'
                    : 'video/mp4';

                return Http::response('', 200, ['Content-Type' => $contentType]);
            },
            'archive.org/services/img/*' => Http::response($this->validThumbnail(), 200, ['Content-Type' => 'image/png']),
        ]);

        $provider = app(InternetArchiveMovieProvider::class);
        $results = collect($provider->search('The Equalizer'));
        $firstItem = $results->filter(
            fn (array $result): bool => str_contains($result['url'], '/download/the-equalizer_202310/'),
        )->values();
        $bundle = $results->filter(
            fn (array $result): bool => str_contains($result['url'], '/download/the-equalizer-3_20261108/'),
        )->values();
        $separateEqualizer3Results = $results->filter(
            fn (array $result): bool => str_contains($result['url'], '/download/the-equalizer-3-2023_202601/'),
        )->values();
        $separateEqualizer3 = $separateEqualizer3Results[0] ?? [];

        $this->assertCount(3, $results);
        $this->assertCount(1, $firstItem);
        $this->assertSame('The Equalizer', $firstItem[0]['title']);
        $this->assertSame('The Equalizer.mp4', $firstItem[0]['source_file']);
        $this->assertSame('https://archive.org/services/img/the-equalizer_202310', $firstItem[0]['poster']);
        $this->assertSame(['The Equalizer 2'], $bundle->pluck('title')->all());
        $this->assertSame([null], $bundle->pluck('poster')->all());
        $this->assertCount(1, $separateEqualizer3Results);
        $this->assertSame('The Equalizer 3 (2023)', $separateEqualizer3['title']);
        $this->assertSame('The_Equalizer_3_(2023)_(Fzmovie.co.za).mkv', $separateEqualizer3['source_file']);
        $this->assertSame(
            'https://archive.org/download/the-equalizer-3-2023_202601/The_Equalizer_3_%282023%29_%28Fzmovie.co.za%29.mkv',
            $separateEqualizer3['url'],
        );
        $this->assertSame(
            'https://archive.org/services/img/the-equalizer-3-2023_202601',
            $separateEqualizer3['poster'],
        );
        $this->assertSame('mkv', $separateEqualizer3['file_extension']);
        $this->assertSame('Matroska', $separateEqualizer3['file_format']);
        $this->assertSame(1_200_000_000, $separateEqualizer3['file_size']);
        $this->assertSame(6537.0, $separateEqualizer3['duration']);
        $this->assertSame([], $results->filter(
            fn (array $result): bool => str_contains($result['url'], '/download/the-equalizer_202407/')
                || str_contains($result['url'], '/download/opening-logos-the-equalizer-dvs/'),
        )->all());

        $equalizerTwo = $bundle->firstWhere('title', 'The Equalizer 2');
        $variants = $provider->resolve($equalizerTwo['url'])['variants'];
        $this->assertCount(1, $variants);
        $this->assertSame($equalizerTwo['url'], $variants[0]['url']);
        $this->assertSame(7272.0, $variants[0]['duration']);
        Http::assertNotSent(fn (Request $request): bool => str_contains(
            $request->url(),
            '/services/img/the-equalizer-3_20261108',
        ));
        Http::assertNotSent(fn (Request $request): bool => str_contains(
            $request->url(),
            '/download/the-equalizer_202407/',
        ) || str_contains($request->url(), '/download/opening-logos-the-equalizer-dvs/'));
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
            'archive.org/services/img/*' => Http::response($this->validThumbnail(), 200, ['Content-Type' => 'image/png']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Sample Film');

        $this->assertCount(10, $results);
        $this->assertSame('Sample Film 1', $results[0]['title']);
        $this->assertSame(
            'https://archive.org/services/img/sample-film-1',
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
                    'equalizer-three' => 'The Equalizer 3',
                    'equalizer-2000' => 'The Equalizer 2000',
                    'equalizer-vfx' => 'The Equalizer VFX Breakdown',
                    'equalizer-trailer' => 'The Equalizer 2 Trailer',
                    'equalizer-music' => 'The Equalizer',
                ];
                $filenames = [
                    'equalizer-one' => 'The Equalizer.mp4',
                    'equalizer-one-copy' => 'The Equalizer.mp4',
                    'equalizer-two' => 'The Equalizer 2.mp4',
                    'equalizer-three' => 'The Equalizer 3.mp4',
                    'equalizer-2000' => 'The Equalizer 2000.mp4',
                    'equalizer-vfx' => 'The Equalizer VFX Breakdown.mp4',
                    'equalizer-trailer' => 'The Equalizer 2 Trailer.mp4',
                    'equalizer-music' => 'The Equalizer.mp4',
                ];
                $years = [
                    'equalizer-one' => '2014',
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
                        'name' => $filenames[$identifier],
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
            'archive.org/services/img/*' => Http::response($this->validThumbnail(), 200, ['Content-Type' => 'image/png']),
        ]);

        $results = app(InternetArchiveMovieProvider::class)->search('The Equalizer');

        $this->assertSame(
            ['The Equalizer (2014)', 'The Equalizer 2 (2018)', 'The Equalizer 3 (2023)'],
            array_column($results, 'title'),
        );
        $this->assertSame(
            [
                'https://archive.org/services/img/equalizer-one',
                'https://archive.org/services/img/equalizer-two',
                'https://archive.org/services/img/equalizer-three',
            ],
            array_column($results, 'poster'),
        );
    }

    private function validThumbnail(): string
    {
        $image = imagecreatetruecolor(300, 450);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 45, 60));
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);

        return $contents ?: '';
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

    public function test_archive_dns_failure_retries_and_recovers_before_reporting_no_results(): void
    {
        Http::preventStrayRequests();
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            $attempts++;
            if ($attempts === 1) {
                throw new ConnectionException('DNS resolution timed out.');
            }

            return Http::response(['response' => ['docs' => []]]);
        });

        $results = app(InternetArchiveMovieProvider::class)->search('Arrival');

        $this->assertSame([], $results);
        $this->assertSame(2, $attempts);
    }

    public function test_archive_dns_exhaustion_is_a_timeout_not_a_no_results_response(): void
    {
        Http::preventStrayRequests();
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            $attempts++;

            throw new ConnectionException('DNS resolution failed.');
        });

        try {
            app(InternetArchiveMovieProvider::class)->search('Arrival');
            $this->fail('A failed Archive request must not be reported as an empty result set.');
        } catch (\RuntimeException $exception) {
            $this->assertStringStartsWith('TIMEOUT:', $exception->getMessage());
        }

        $this->assertSame(3, $attempts);
    }

    public function test_transient_archive_server_failure_does_not_discard_other_verified_candidates(): void
    {
        Http::preventStrayRequests();
        $unavailableMetadataAttempts = 0;
        Http::fake(function (Request $request) use (&$unavailableMetadataAttempts) {
            $url = $request->url();
            if (str_contains($url, 'advancedsearch.php')) {
                return Http::response(['response' => ['docs' => [
                    ['identifier' => 'temporarily-unavailable', 'title' => 'Arrival', 'mediatype' => 'movies'],
                    ['identifier' => 'verified-arrival', 'title' => 'Arrival', 'mediatype' => 'movies'],
                ]]]);
            }
            if (str_contains($url, '/metadata/temporarily-unavailable')) {
                $unavailableMetadataAttempts++;

                return Http::response([], 503);
            }
            if (str_contains($url, '/metadata/verified-arrival')) {
                return Http::response([
                    'metadata' => ['mediatype' => 'movies', 'title' => 'Arrival'],
                    'files' => [[
                        'name' => 'Arrival.mp4',
                        'format' => 'MPEG4',
                        'size' => '120000000',
                        'length' => '01:35:00',
                    ]],
                ]);
            }
            if (str_contains($url, '/download/verified-arrival/')) {
                return Http::response('', 200, ['Content-Type' => 'video/mp4']);
            }

            return Http::response('', 404);
        });

        $results = app(InternetArchiveMovieProvider::class)->search('Arrival');

        $this->assertSame(['Arrival'], array_column($results, 'title'));
        $this->assertSame(3, $unavailableMetadataAttempts);
    }
}
