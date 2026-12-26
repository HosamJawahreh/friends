<?php

namespace Tests\Feature;

use App\Support\SubsourceSubtitleProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class SubsourceSubtitleProviderTest extends TestCase
{
    public function test_downloads_an_exact_arabic_movie_subtitle_and_preserves_release_metadata(): void
    {
        $provider = $this->configuredProvider();
        $archive = $this->subtitleArchive([
            'John Q 2002.srt' => "1\n00:00:01,000 --> 00:00:02,000\nمرحبا بالعالم\n",
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::sequence()
                ->pushStatus(503)
                ->push([
                    'success' => true,
                    'data' => [[
                        'movieId' => 53146,
                        'title' => 'John Q',
                        'type' => 'movie',
                        'releaseYear' => 2002,
                        'imdbId' => 'tt0251160',
                        'season' => null,
                    ]],
                ]),
            'api.subsource.net/api/v1/subtitles?*' => Http::response([
                'success' => true,
                'data' => [[
                    'subtitleId' => 2941376,
                    'movieId' => 53146,
                    'language' => 'arabic',
                    'releaseInfo' => ['John.Q.2002.1080p.BluRay.x265-RARBG'],
                    'hearingImpaired' => false,
                    'downloads' => 198,
                    'contributors' => [['displayname' => 'Subtitle Uploader']],
                ]],
                'pagination' => ['page' => 1, 'pages' => 1],
            ]),
            'api.subsource.net/api/v1/subtitles/2941376/download' => Http::response(
                $archive,
                200,
                ['Content-Type' => 'application/zip'],
            ),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
        );

        $this->assertSame([
            'path' => 'movies/john-q.ar.srt',
            'status' => 'attached',
            'metadata' => [
                'provider' => 'SubSource',
                'release' => 'John.Q.2002.1080p.BluRay.x265-RARBG',
                'uploader' => 'Subtitle Uploader',
            ],
        ], $result);
        $this->assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nمرحبا بالعالم\n",
            Storage::disk('local')->get('movies/john-q.ar.srt'),
        );

        $requests = Http::recorded()->map(static fn (array $record): Request => $record[0]);
        $this->assertSame([
            [
                'path' => '/api/v1/movies/search',
                'query' => ['searchType' => 'imdb', 'imdb' => 'tt0251160'],
                'api_key_present' => true,
            ],
            [
                'path' => '/api/v1/movies/search',
                'query' => ['searchType' => 'imdb', 'imdb' => 'tt0251160'],
                'api_key_present' => true,
            ],
            [
                'path' => '/api/v1/subtitles',
                'query' => [
                    'movieId' => '53146',
                    'language' => 'arabic',
                    'hearingImpaired' => '0',
                    'page' => '1',
                ],
                'api_key_present' => true,
            ],
            [
                'path' => '/api/v1/subtitles/2941376/download',
                'query' => [],
                'api_key_present' => true,
            ],
        ], $requests->map(static function (Request $request): array {
            $query = [];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return [
                'path' => parse_url($request->url(), PHP_URL_PATH),
                'query' => $query,
                'api_key_present' => $request->hasHeader('X-API-Key'),
            ];
        })->all());
    }

    public function test_extracts_only_the_requested_season_and_episode_from_a_series_archive(): void
    {
        $provider = $this->configuredProvider();
        $archive = $this->subtitleArchive([
            'Sherlock.S01E01.1080i.BluRay.REMUX.srt' => "1\n00:00:01,000 --> 00:00:02,000\nالحلقة الأولى\n",
            'Sherlock.S01E02.1080i.BluRay.REMUX.srt' => "1\n00:00:01,000 --> 00:00:02,000\nالحلقة الثانية\n",
            'Sherlock.S02E02.1080i.BluRay.REMUX.srt' => "1\n00:00:01,000 --> 00:00:02,000\nالموسم الخطأ\n",
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response([
                'success' => true,
                'data' => [[
                    'movieId' => 80279,
                    'title' => 'Sherlock',
                    'type' => 'tvseries',
                    'releaseYear' => 2010,
                    'imdbId' => 'tt1475582',
                    'season' => 1,
                ]],
            ]),
            'api.subsource.net/api/v1/subtitles?*' => Http::response([
                'success' => true,
                'data' => [[
                    'subtitleId' => 2826627,
                    'movieId' => 80279,
                    'language' => 'arabic',
                    'releaseInfo' => ['Sherlock.S01.1080i.BluRay.REMUX.AVC'],
                    'hearingImpaired' => false,
                    'contributors' => [['displayname' => 'Uploader']],
                ]],
                'pagination' => ['page' => 1, 'pages' => 1],
            ]),
            'api.subsource.net/api/v1/subtitles/2826627/download' => Http::response($archive),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
            'Sherlock.S01E02.1080i.BluRay.REMUX.AVC',
        );

        $this->assertSame('attached', $result['status']);
        $this->assertSame(
            'series/sherlock/Season 01/Sherlock.S01E02.ar.srt',
            $result['path'],
        );
        $this->assertStringContainsString(
            'الحلقة الثانية',
            Storage::disk('local')->get($result['path']),
        );
        $this->assertStringNotContainsString(
            'الحلقة الأولى',
            Storage::disk('local')->get($result['path']),
        );
    }

    public function test_rejects_a_subtitle_with_a_conflicting_release(): void
    {
        $provider = $this->configuredProvider();
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response([
                'success' => true,
                'data' => [[
                    'movieId' => 53146,
                    'title' => 'John Q',
                    'type' => 'movie',
                    'releaseYear' => 2002,
                    'imdbId' => 'tt0251160',
                    'season' => null,
                ]],
            ]),
            'api.subsource.net/api/v1/subtitles?*' => Http::response([
                'success' => true,
                'data' => [[
                    'subtitleId' => 123,
                    'movieId' => 53146,
                    'language' => 'arabic',
                    'releaseInfo' => ['John.Q.2002.720p.WEB-DL.x265'],
                    'hearingImpaired' => false,
                ]],
                'pagination' => ['page' => 1, 'pages' => 1],
            ]),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
            'John.Q.2002.1080p.BluRay.x264.mp4',
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        $this->assertCount(2, Http::recorded());
    }

    public function test_interactive_search_applies_the_video_release_to_every_matching_media_result(): void
    {
        $provider = $this->configuredProvider();
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response([
                'success' => true,
                'data' => [
                    [
                        'movieId' => 53146,
                        'title' => 'John Q',
                        'type' => 'movie',
                        'releaseYear' => 2002,
                        'imdbId' => 'tt0251160',
                        'season' => null,
                        'subtitleCount' => 2,
                    ],
                    [
                        'movieId' => 53147,
                        'title' => 'John Q',
                        'type' => 'movie',
                        'releaseYear' => 2002,
                        'imdbId' => 'tt0251160',
                        'season' => null,
                        'subtitleCount' => 1,
                    ],
                ],
            ]),
            'api.subsource.net/api/v1/subtitles?*' => function (Request $request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
                $movieId = (int) ($parameters['movieId'] ?? 0);
                $subtitleId = $movieId === 53146 ? 2941376 : 2941377;
                $release = $movieId === 53146
                    ? 'John.Q.2002.1080p.WEB-DL'
                    : 'John.Q.2002.1080p.WEB-DL.x265';

                return Http::response([
                    'success' => true,
                    'data' => [[
                        'subtitleId' => $subtitleId,
                        'movieId' => $movieId,
                        'language' => 'english',
                        'releaseInfo' => [$release],
                        'hearingImpaired' => false,
                    ]],
                    'pagination' => ['page' => 1, 'pages' => 1],
                ]);
            },
        ]);
        Http::preventStrayRequests();

        $result = $provider->searchCandidates(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'en',
            'John.Q.2002.1080p.WEB-DL.x264.mp4',
        );

        $this->assertSame('available', $result['status']);
        $this->assertCount(1, $result['results']);
        $this->assertSame(2941376, $result['results'][0]['subtitle_id']);
    }

    public function test_does_not_attach_a_subtitle_without_a_matching_video_release(): void
    {
        $provider = $this->configuredProvider();
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response($this->movieSearchResponse()),
            'api.subsource.net/api/v1/subtitles?*' => Http::response([
                'success' => true,
                'data' => [[
                    'subtitleId' => 2941376,
                    'movieId' => 53146,
                    'language' => 'arabic',
                    'releaseInfo' => ['John.Q.2002'],
                    'hearingImpaired' => false,
                ]],
                'pagination' => ['page' => 1, 'pages' => 1],
            ]),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        $this->assertCount(2, Http::recorded());
    }

    public function test_rejects_an_exact_title_result_from_a_different_year(): void
    {
        $provider = $this->configuredProvider();
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response([
                'success' => true,
                'data' => [[
                    'movieId' => 53146,
                    'title' => 'John Q',
                    'type' => 'movie',
                    'releaseYear' => 2001,
                    'imdbId' => 'tt0251160',
                    'season' => null,
                ]],
            ]),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch('John Q', 2002, null, null, null, 'movies/john-q');

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        $this->assertCount(1, Http::recorded());
    }

    public function test_rejects_a_series_archive_that_does_not_contain_the_requested_episode(): void
    {
        $provider = $this->configuredProvider();
        $archive = $this->subtitleArchive([
            'Sherlock.S01E01.srt' => "1\n00:00:01,000 --> 00:00:02,000\nالحلقة الأولى\n",
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response([
                'success' => true,
                'data' => [[
                    'movieId' => 80279,
                    'title' => 'Sherlock',
                    'type' => 'tvseries',
                    'releaseYear' => 2010,
                    'imdbId' => 'tt1475582',
                    'season' => 1,
                ]],
            ]),
            'api.subsource.net/api/v1/subtitles?*' => Http::response([
                'success' => true,
                'data' => [[
                    'subtitleId' => 2826627,
                    'movieId' => 80279,
                    'language' => 'arabic',
                    'releaseInfo' => ['Sherlock.S01.1080p.BluRay'],
                    'hearingImpaired' => false,
                ]],
                'pagination' => ['page' => 1, 'pages' => 1],
            ]),
            'api.subsource.net/api/v1/subtitles/2826627/download' => Http::response($archive),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
            'Sherlock.S01E02.1080p.BluRay.REMUX.AVC',
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        Storage::disk('local')->assertMissing('series/sherlock/Season 01/Sherlock.S01E02.ar.srt');
    }

    public function test_invalid_cached_archive_is_removed_before_retrying_the_same_candidate(): void
    {
        $provider = $this->configuredProvider();
        config(['services.subtitle_search.providers.subsource.minimum_interval_ms' => 0]);
        $validArchive = $this->subtitleArchive([
            'John Q 2002.srt' => "1\n00:00:01,000 --> 00:00:02,000\nمرحبا بالعالم\n",
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response($this->movieSearchResponse()),
            'api.subsource.net/api/v1/subtitles?*' => Http::response($this->movieSubtitleResponse()),
            'api.subsource.net/api/v1/subtitles/2941376/download' => Http::sequence()
                ->push($this->subtitleArchive(['README.txt' => 'No subtitle file']))
                ->push($validArchive),
        ]);
        Http::preventStrayRequests();

        $first = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
        );
        $second = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q-retry',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
        );

        $this->assertSame('no_match', $first['status']);
        $this->assertSame('attached', $second['status']);
        Http::assertSentCount(4);
    }

    public function test_interactive_search_excludes_subsource_results_for_a_different_episode(): void
    {
        $provider = $this->configuredProvider();
        config(['services.subtitle_search.providers.subsource.minimum_interval_ms' => 0]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response([
                'success' => true,
                'data' => [[
                    'movieId' => 80279,
                    'title' => 'Sherlock',
                    'type' => 'tvseries',
                    'releaseYear' => 2010,
                    'imdbId' => 'tt1475582',
                    'season' => 1,
                ]],
            ]),
            'api.subsource.net/api/v1/subtitles?*' => Http::response([
                'success' => true,
                'data' => [
                    [
                        'subtitleId' => 101,
                        'movieId' => 80279,
                        'language' => 'english',
                        'releaseInfo' => ['Sherlock.S01E01.1080p.BluRay'],
                        'hearingImpaired' => false,
                    ],
                    [
                        'subtitleId' => 102,
                        'movieId' => 80279,
                        'language' => 'english',
                        'releaseInfo' => ['Sherlock.S01E02.1080p.BluRay'],
                        'hearingImpaired' => false,
                    ],
                ],
                'pagination' => ['page' => 1, 'pages' => 1],
            ]),
        ]);
        Http::preventStrayRequests();

        $result = $provider->searchCandidates(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'en',
        );

        $this->assertSame('available', $result['status']);
        $this->assertSame([102], array_column($result['results'], 'subtitle_id'));
    }

    public function test_converts_windows_1256_arabic_subtitles_to_utf8(): void
    {
        $provider = $this->configuredProvider();
        $encodedContents = base64_decode(
            file_get_contents(base_path('tests/Fixtures/Subtitles/windows-1256.srt.base64')),
            true,
        );
        $this->assertIsString($encodedContents);
        $archive = $this->subtitleArchive(['John Q 2002.srt' => $encodedContents]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response($this->movieSearchResponse()),
            'api.subsource.net/api/v1/subtitles?*' => Http::response($this->movieSubtitleResponse()),
            'api.subsource.net/api/v1/subtitles/2941376/download' => Http::response($archive),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q-cp1256',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
        );
        $saved = Storage::disk('local')->get($result['path']);

        $this->assertSame('attached', $result['status']);
        $this->assertTrue(mb_check_encoding($saved, 'UTF-8'));
        $this->assertStringContainsString('مرحبا بالعالم', $saved);
    }

    public function test_preserves_vtt_downloads_with_the_vtt_extension(): void
    {
        $provider = $this->configuredProvider();
        $archive = $this->subtitleArchive([
            'John Q 2002.vtt' => "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nمرحبا\n",
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response($this->movieSearchResponse()),
            'api.subsource.net/api/v1/subtitles?*' => Http::response($this->movieSubtitleResponse()),
            'api.subsource.net/api/v1/subtitles/2941376/download' => Http::response($archive),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q-vtt',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
        );

        $this->assertSame('movies/john-q-vtt.ar.vtt', $result['path']);
        Storage::disk('local')->assertExists($result['path']);
    }

    public function test_reuses_cached_searches_and_download_archives_for_repeated_imports(): void
    {
        $provider = $this->configuredProvider();
        $archive = $this->subtitleArchive([
            'John Q 2002.srt' => "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response($this->movieSearchResponse()),
            'api.subsource.net/api/v1/subtitles?*' => Http::response($this->movieSubtitleResponse()),
            'api.subsource.net/api/v1/subtitles/2941376/download' => Http::response($archive),
        ]);
        Http::preventStrayRequests();

        $first = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
        );
        $second = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q-copy',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
        );

        $this->assertSame('attached', $first['status']);
        $this->assertSame('attached', $second['status']);
        $this->assertCount(3, Http::recorded());
        Storage::disk('local')->assertExists('movies/john-q-copy.ar.srt');
    }

    public function test_returns_unavailable_when_the_api_is_temporarily_unavailable(): void
    {
        $provider = $this->configuredProvider();
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::sequence()
                ->pushStatus(503)
                ->pushStatus(503)
                ->pushStatus(503),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch('John Q', 2002, 'tt0251160', null, null, 'movies/john-q');

        $this->assertSame(['path' => null, 'status' => 'unavailable'], $result);
        $this->assertCount(3, Http::recorded());
    }

    public function test_reuses_an_existing_valid_subtitle_without_api_requests(): void
    {
        $provider = $this->configuredProvider();
        Storage::disk('local')->put(
            'movies/john-q.ar.srt',
            "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
        );
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch('John Q', 2002, 'tt0251160', null, null, 'movies/john-q');

        $this->assertSame(['path' => 'movies/john-q.ar.srt', 'status' => 'attached'], $result);
        $this->assertCount(0, Http::recorded());
    }

    public function test_refresh_bypasses_an_existing_subtitle_and_downloads_the_matching_release_again(): void
    {
        $provider = $this->configuredProvider();
        Storage::disk('local')->put(
            'movies/john-q.ar.srt',
            "1\n00:00:08,000 --> 00:00:09,000\nقديم\n",
        );
        $archive = $this->subtitleArchive([
            'John Q 2002.srt' => "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response($this->movieSearchResponse()),
            'api.subsource.net/api/v1/subtitles?*' => Http::response($this->movieSubtitleResponse()),
            'api.subsource.net/api/v1/subtitles/2941376/download' => Http::response($archive),
        ]);
        Http::preventStrayRequests();

        $result = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
            'John.Q.2002.1080p.BluRay.x265-RARBG.mp4',
            true,
        );

        $this->assertSame('attached', $result['status']);
        $this->assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
            Storage::disk('local')->get('movies/john-q.ar.srt'),
        );
        $this->assertCount(3, Http::recorded());
    }

    private function configuredProvider(): SubsourceSubtitleProvider
    {
        config([
            'services.subsource.api_key' => 'test-subsource-key',
            'services.subsource.base_url' => 'https://api.subsource.net/api/v1',
        ]);
        Cache::flush();
        Storage::fake('local');

        return app(SubsourceSubtitleProvider::class);
    }

    /** @param array<string, string> $files */
    private function subtitleArchive(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'subsource-test-');
        if ($path === false) {
            $this->fail('A temporary subtitle archive could not be created.');
        }

        try {
            $archive = new ZipArchive;
            if ($archive->open($path, ZipArchive::OVERWRITE) !== true) {
                $this->fail('A temporary subtitle archive could not be opened.');
            }

            foreach ($files as $filename => $contents) {
                $archive->addFromString($filename, $contents);
            }
            $archive->close();

            $contents = file_get_contents($path);
            if (! is_string($contents)) {
                $this->fail('A temporary subtitle archive could not be read.');
            }

            return $contents;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** @return array{success: true, data: list<array<string, mixed>>} */
    private function movieSearchResponse(): array
    {
        return [
            'success' => true,
            'data' => [[
                'movieId' => 53146,
                'title' => 'John Q',
                'type' => 'movie',
                'releaseYear' => 2002,
                'imdbId' => 'tt0251160',
                'season' => null,
            ]],
        ];
    }

    /** @return array{success: true, data: list<array<string, mixed>>, pagination: array<string, int>} */
    private function movieSubtitleResponse(): array
    {
        return [
            'success' => true,
            'data' => [[
                'subtitleId' => 2941376,
                'movieId' => 53146,
                'language' => 'arabic',
                'releaseInfo' => ['John.Q.2002.1080p.BluRay.x265-RARBG'],
                'hearingImpaired' => false,
                'downloads' => 198,
                'contributors' => [['displayname' => 'Subtitle Uploader']],
            ]],
            'pagination' => ['page' => 1, 'pages' => 1],
        ];
    }
}
