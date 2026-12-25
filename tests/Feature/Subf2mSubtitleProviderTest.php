<?php

namespace Tests\Feature;

use App\Support\FilmohubSubtitleProvider;
use App\Support\SubdlSubtitleProvider;
use App\Support\Subf2mSubtitleProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class Subf2mSubtitleProviderTest extends TestCase
{
    public function test_downloads_an_exact_arabic_movie_subtitle_and_caches_search_pages(): void
    {
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/john-q',
                'John Q. (2002)',
            )),
            'subf2m.co/subtitles/john-q' => Http::response($this->titlePage('John Q.', 2002, 'tt0251160')),
            'subf2m.co/subtitles/john-q/arabic' => Http::response($this->subtitleList(
                'John Q. 720p BluRay',
                'AlyManzalawy',
                '/subtitles/john-q/arabic/2980592',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592' => Http::response($this->subtitleDetail(
                'John Q.',
                'John Q. 720p BluRay',
                'AlyManzalawy',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592/download' => Http::response('', 302, [
                'Location' => 'https://isubcdn.com/subtitles/john-q-arabic.zip',
            ]),
            'isubcdn.com/subtitles/john-q-arabic.zip' => Http::response(
                file_get_contents(base_path('tests/Fixtures/Subtitles/utf-8.srt')),
            ),
        ]);
        Http::preventStrayRequests();

        $provider = app(FilmohubSubtitleProvider::class);
        $first = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );
        $second = $provider->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q-copy',
        );

        Http::assertSentCount(8);
        $this->assertSame('attached', $first['status']);
        $this->assertSame('Subf2m', $first['metadata']['provider']);
        $this->assertSame('John Q. 720p BluRay', $first['metadata']['release']);
        $this->assertSame('AlyManzalawy', $first['metadata']['uploader']);
        Storage::disk('local')->assertExists('movies/john-q.ar.srt');
        $this->assertStringContainsString('مرحبا بالعالم', Storage::disk('local')->get('movies/john-q.ar.srt'));
        $this->assertSame('attached', $second['status']);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://subf2m.co/subtitles/searchbytitle')
                && ($query['query'] ?? null) === 'John Q 2002'
                && $request->hasHeader('User-Agent');
        });
    }

    public function test_prefers_the_arabic_subtitle_matching_the_selected_filmohub_release(): void
    {
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/john-q',
                'John Q. (2002)',
            )),
            'subf2m.co/subtitles/john-q' => Http::response($this->titlePage('John Q.', 2002, 'tt0251160')),
            'subf2m.co/subtitles/john-q/arabic' => Http::response(
                $this->subtitleList('John.Q.2002.1080p.WEB-DL', 'WebUploader', '/subtitles/john-q/arabic/1080')
                .$this->subtitleList('John.Q.2002.720p.BluRay', 'BluRayUploader', '/subtitles/john-q/arabic/720'),
            ),
            'subf2m.co/subtitles/john-q/arabic/1080' => Http::response($this->subtitleDetail(
                'John Q.',
                'John.Q.2002.1080p.WEB-DL',
                'WebUploader',
                '/subtitles/john-q/arabic/1080/download',
            )),
            'subf2m.co/subtitles/john-q/arabic/720' => Http::response($this->subtitleDetail(
                'John Q.',
                'John.Q.2002.720p.BluRay',
                'BluRayUploader',
                '/subtitles/john-q/arabic/720/download',
            )),
            'subf2m.co/subtitles/john-q/arabic/720/download' => Http::response('', 302, [
                'Location' => 'https://isubcdn.com/subtitles/john-q-bluray.zip',
            ]),
            'isubcdn.com/subtitles/john-q-bluray.zip' => Http::response(
                file_get_contents(base_path('tests/Fixtures/Subtitles/utf-8.srt')),
            ),
        ]);
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
            'John.Q.2002.720p.BluRay.x264.mp4',
        );

        $this->assertSame('attached', $result['status']);
        $this->assertSame('John.Q.2002.720p.BluRay', $result['metadata']['release']);
        $this->assertSame('BluRayUploader', $result['metadata']['uploader']);
        Http::assertNotSent(fn (Request $request): bool => str_contains(
            $request->url(),
            '/subtitles/john-q/arabic/1080',
        ));
    }

    public function test_rejects_a_wrong_episode_release_before_opening_its_download_page(): void
    {
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/sherlock-season-1',
                'Sherlock - First Season (2010)',
            )),
            'subf2m.co/subtitles/sherlock-season-1' => Http::response($this->titlePage('Sherlock - Season 1', 2010, 'tt1475582')),
            'subf2m.co/subtitles/sherlock-season-1/arabic' => Http::response($this->subtitleList(
                'Sherlock.S01E01.720p.WEB-DL',
                'Uploader',
                '/subtitles/sherlock-season-1/arabic/1001',
                'Sherlock - Season 1',
                2010,
                'tt1475582',
            )),
        ]);
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        Http::assertSentCount(3);
    }

    #[DataProvider('mismatchedMovieIdentityCases')]
    public function test_rejects_a_movie_subtitle_page_with_a_different_imdb_id_or_year(
        int $pageYear,
        string $pageImdbId,
    ): void {
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/john-q',
                'John Q. (2002)',
            )),
            'subf2m.co/subtitles/john-q' => Http::response($this->titlePage('John Q.', $pageYear, $pageImdbId)),
        ]);
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        Http::assertSentCount(2);
    }

    public function test_uses_subdl_when_subf2m_has_no_exact_episode_match(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/sherlock-season-1',
                'Sherlock - First Season (2010)',
            )),
            'subf2m.co/subtitles/sherlock-season-1' => Http::response($this->titlePage('Sherlock - Season 1', 2010, 'tt1475582')),
            'subf2m.co/subtitles/sherlock-season-1/arabic' => Http::response($this->subtitleList(
                'Sherlock.S01E01.720p.WEB-DL',
                'Uploader',
                '/subtitles/sherlock-season-1/arabic/1001',
                'Sherlock - Season 1',
                2010,
                'tt1475582',
            )),
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'Arabic',
                    'season' => 1,
                    'episode' => 2,
                    'release_name' => 'Sherlock.S01E02.ar.srt',
                    'files' => [[
                        'file_name' => 'Sherlock.S01E02.ar.srt',
                        'url' => 'https://dl.subdl.com/subtitle/sherlock-s01e02',
                    ]],
                ]],
            ]),
            'dl.subdl.com/subtitle/sherlock-s01e02' => Http::response(
                file_get_contents(base_path('tests/Fixtures/Subtitles/utf-8.srt')),
            ),
        ]);
        Http::preventStrayRequests();

        $result = app(FilmohubSubtitleProvider::class)->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
        );

        $this->assertSame('attached', $result['status']);
        $this->assertSame('SubDL', $result['metadata']['provider']);
        Storage::disk('local')->assertExists($result['path']);
    }

    public function test_saves_vtt_subtitles_with_the_correct_extension(): void
    {
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/john-q',
                'John Q. (2002)',
            )),
            'subf2m.co/subtitles/john-q' => Http::response($this->titlePage('John Q.', 2002, 'tt0251160')),
            'subf2m.co/subtitles/john-q/arabic' => Http::response($this->subtitleList(
                'John Q. 720p WEB-DL',
                'AlyManzalawy',
                '/subtitles/john-q/arabic/2980592',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592' => Http::response($this->subtitleDetail(
                'John Q.',
                'John Q. 720p WEB-DL',
                'AlyManzalawy',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592/download' => Http::response('', 302, [
                'Location' => 'https://isubcdn.com/subtitles/john-q-arabic.vtt',
            ]),
            'isubcdn.com/subtitles/john-q-arabic.vtt' => Http::response(
                file_get_contents(base_path('tests/Fixtures/Subtitles/utf-8.vtt')),
            ),
        ]);
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );

        $this->assertSame('movies/john-q.ar.vtt', $result['path']);
        Storage::disk('local')->assertExists($result['path']);
        $this->assertStringContainsString('WEBVTT', Storage::disk('local')->get($result['path']));
    }

    public function test_does_not_follow_a_download_redirect_to_an_unapproved_host(): void
    {
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/john-q',
                'John Q. (2002)',
            )),
            'subf2m.co/subtitles/john-q' => Http::response($this->titlePage('John Q.', 2002, 'tt0251160')),
            'subf2m.co/subtitles/john-q/arabic' => Http::response($this->subtitleList(
                'John Q. 720p BluRay',
                'AlyManzalawy',
                '/subtitles/john-q/arabic/2980592',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592' => Http::response($this->subtitleDetail(
                'John Q.',
                'John Q. 720p BluRay',
                'AlyManzalawy',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592/download' => Http::response('', 302, [
                'Location' => 'https://example.com/unapproved.zip',
            ]),
        ]);
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );

        $this->assertSame(['path' => null, 'status' => 'unavailable'], $result);
        Http::assertSentCount(5);
    }

    public function test_reports_a_forbidden_subtitle_download_as_unavailable(): void
    {
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/john-q',
                'John Q. (2002)',
            )),
            'subf2m.co/subtitles/john-q' => Http::response($this->titlePage('John Q.', 2002, 'tt0251160')),
            'subf2m.co/subtitles/john-q/arabic' => Http::response($this->subtitleList(
                'John Q. 720p BluRay',
                'AlyManzalawy',
                '/subtitles/john-q/arabic/2980592',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592' => Http::response($this->subtitleDetail(
                'John Q.',
                'John Q. 720p BluRay',
                'AlyManzalawy',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592/download' => Http::response('Forbidden', 403),
        ]);
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );

        $this->assertSame(['path' => null, 'status' => 'unavailable'], $result);
    }

    public function test_rejects_a_subtitle_marked_arabic_when_its_text_is_not_arabic(): void
    {
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/john-q',
                'John Q. (2002)',
            )),
            'subf2m.co/subtitles/john-q' => Http::response($this->titlePage('John Q.', 2002, 'tt0251160')),
            'subf2m.co/subtitles/john-q/arabic' => Http::response($this->subtitleList(
                'John Q. 720p BluRay',
                'AlyManzalawy',
                '/subtitles/john-q/arabic/2980592',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592' => Http::response($this->subtitleDetail(
                'John Q.',
                'John Q. 720p BluRay',
                'AlyManzalawy',
            )),
            'subf2m.co/subtitles/john-q/arabic/2980592/download' => Http::response('', 302, [
                'Location' => 'https://isubcdn.com/subtitles/john-q-english.srt',
            ]),
            'isubcdn.com/subtitles/john-q-english.srt' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nHello there.\n",
            ),
        ]);
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        Storage::disk('local')->assertMissing('movies/john-q.ar.srt');
    }

    public static function mismatchedMovieIdentityCases(): array
    {
        return [
            'different imdb identifier' => [2002, 'tt0000001'],
            'different release year' => [2001, 'tt0251160'],
        ];
    }

    public function test_extracts_only_the_requested_episode_from_a_season_archive(): void
    {
        Storage::fake('local');
        $archive = $this->subtitleArchive([
            'Sherlock.S01E01.srt' => "1\n00:00:01,000 --> 00:00:02,000\nالحلقة الأولى\n",
            'Sherlock.S01E02.srt' => "1\n00:00:01,000 --> 00:00:02,000\nالحلقة الثانية\n",
        ]);
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/sherlock-season-1',
                'Sherlock - First Season (2010)',
            )),
            'subf2m.co/subtitles/sherlock-season-1' => Http::response($this->titlePage('Sherlock - Season 1', 2010, 'tt1475582')),
            'subf2m.co/subtitles/sherlock-season-1/arabic' => Http::response($this->subtitleList(
                'Sherlock S01 Complete',
                'Uploader',
                '/subtitles/sherlock-season-1/arabic/2001',
                'Sherlock - Season 1',
                2010,
                'tt1475582',
            )),
            'subf2m.co/subtitles/sherlock-season-1/arabic/2001' => Http::response($this->subtitleDetail(
                'Sherlock',
                'Sherlock S01 Complete',
                'Uploader',
                '/subtitles/sherlock-season-1/arabic/2001/download',
            )),
            'subf2m.co/subtitles/sherlock-season-1/arabic/2001/download' => Http::response('', 302, [
                'Location' => 'https://isubcdn.com/subtitles/sherlock-season-1.zip',
            ]),
            'isubcdn.com/subtitles/sherlock-season-1.zip' => Http::response($archive),
        ]);
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
        );

        $this->assertSame('attached', $result['status']);
        $this->assertSame('Sherlock S01 Complete', $result['metadata']['release']);
        $this->assertStringContainsString(
            'الحلقة الثانية',
            Storage::disk('local')->get('series/sherlock/Season 01/Sherlock.S01E02.ar.srt'),
        );
        $this->assertStringNotContainsString(
            'الحلقة الأولى',
            Storage::disk('local')->get('series/sherlock/Season 01/Sherlock.S01E02.ar.srt'),
        );
    }

    public function test_extracts_the_requested_episode_from_a_multi_season_archive(): void
    {
        Storage::fake('local');
        $archive = $this->subtitleArchive([
            'Sherlock_S2_-_Episode_2.srt' => "1\n00:00:01,000 --> 00:00:02,000\nحلقة الموسم الثاني الثانية\n",
            'Sherlock_S2_-_Episode_3.srt' => "1\n00:00:01,000 --> 00:00:02,000\nحلقة الموسم الثاني الثالثة\n",
            'Sherlock_S3_-_Episode_2.srt' => "1\n00:00:01,000 --> 00:00:02,000\nحلقة الموسم الثالث الثانية\n",
        ]);
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response($this->searchResults(
                '/subtitles/sherlock-first-season',
                'Sherlock - First Season (2010)',
            )),
            'subf2m.co/subtitles/sherlock-first-season' => Http::response(
                $this->titlePage('Sherlock - First Season', 2010, 'tt1475582'),
            ),
            'subf2m.co/subtitles/sherlock-first-season/arabic' => Http::response($this->subtitleList(
                'Sherlock (S1+S2+S3+S4+SP)',
                'SameerAbuRub1',
                '/subtitles/sherlock-first-season/arabic/2389632',
                'Sherlock - First Season',
                2010,
                'tt1475582',
            )),
            'subf2m.co/subtitles/sherlock-first-season/arabic/2389632' => Http::response($this->subtitleDetail(
                '',
                'Sherlock (S1+S2+S3+S4+SP)',
                'SameerAbuRub1',
                '/subtitles/sherlock-first-season/arabic/2389632/download',
            )),
            'subf2m.co/subtitles/sherlock-first-season/arabic/2389632/download' => Http::response('', 302, [
                'Location' => 'https://isubcdn.com/subtitles/sherlock-complete.zip',
            ]),
            'isubcdn.com/subtitles/sherlock-complete.zip' => Http::response($archive),
        ]);
        Http::preventStrayRequests();

        $provider = app(Subf2mSubtitleProvider::class);
        $episodes = [
            [2, 2, 'حلقة الموسم الثاني الثانية'],
            [2, 3, 'حلقة الموسم الثاني الثالثة'],
            [3, 2, 'حلقة الموسم الثالث الثانية'],
        ];

        foreach ($episodes as [$seasonNumber, $episodeNumber, $expectedText]) {
            $targetPath = sprintf('series/sherlock/Season %02d/Sherlock.S%02dE%02d', $seasonNumber, $seasonNumber, $episodeNumber);
            $result = $provider->downloadBestMatch(
                'Sherlock',
                2010,
                'tt1475582',
                $seasonNumber,
                $episodeNumber,
                $targetPath,
            );

            $this->assertSame('attached', $result['status']);
            $this->assertStringContainsString($expectedText, Storage::disk('local')->get($targetPath.'.ar.srt'));
        }
    }

    public function test_manual_refresh_bypasses_cached_subf2m_search_pages(): void
    {
        Cache::flush();
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response('<div class="byTitle"></div>'),
        ]);
        Http::preventStrayRequests();

        $provider = app(Subf2mSubtitleProvider::class);
        $first = $provider->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            2,
            2,
            'series/sherlock/Season 02/Sherlock.S02E02.first',
        );
        $refreshed = $provider->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            2,
            2,
            'series/sherlock/Season 02/Sherlock.S02E02.refreshed',
            refreshCache: true,
        );

        $this->assertSame('no_match', $first['status']);
        $this->assertSame('no_match', $refreshed['status']);
        Http::assertSentCount(2);
    }

    public function test_subdl_is_used_when_subf2m_is_temporarily_unavailable(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'subf2m.co/subtitles/searchbytitle*' => Http::response('Unavailable', 503),
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'Arabic',
                    'release_name' => 'John.Q.2002.ar.srt',
                    'files' => [[
                        'file_name' => 'John.Q.2002.ar.srt',
                        'url' => 'https://dl.subdl.com/subtitle/john-q',
                    ]],
                ]],
            ]),
            'dl.subdl.com/subtitle/john-q' => Http::response(
                file_get_contents(base_path('tests/Fixtures/Subtitles/utf-8.srt')),
            ),
        ]);
        Http::preventStrayRequests();

        $result = app(FilmohubSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );

        $this->assertSame('attached', $result['status']);
        $this->assertSame('SubDL', $result['metadata']['provider']);
        Storage::disk('local')->assertExists($result['path']);
        Http::assertSent(fn (Request $request): bool => str_starts_with(
            $request->url(),
            'https://api.subdl.com/api/v1/subtitles',
        ));
    }

    public function test_subdl_fallback_runs_when_the_primary_provider_throws(): void
    {
        $primary = \Mockery::mock(Subf2mSubtitleProvider::class);
        $primary->shouldReceive('downloadBestMatch')
            ->once()
            ->andThrow(new RuntimeException('Temporary parser failure.'));
        $fallback = \Mockery::mock(SubdlSubtitleProvider::class);
        $fallback->shouldReceive('downloadBestMatch')
            ->once()
            ->andReturn([
                'path' => 'movies/john-q.ar.srt',
                'status' => 'attached',
                'metadata' => ['provider' => 'SubDL'],
            ]);
        $this->app->instance(Subf2mSubtitleProvider::class, $primary);
        $this->app->instance(SubdlSubtitleProvider::class, $fallback);

        $result = app(FilmohubSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );

        $this->assertSame('attached', $result['status']);
        $this->assertSame('SubDL', $result['metadata']['provider']);
    }

    public function test_manual_subtitle_retry_forces_a_fresh_primary_search(): void
    {
        $primary = \Mockery::mock(Subf2mSubtitleProvider::class);
        $primary->shouldReceive('downloadBestMatch')
            ->once()
            ->with('John Q', 2002, 'tt0251160', null, null, 'movies/john-q', 'John.Q.mp4', true)
            ->andReturn(['path' => 'movies/john-q.ar.srt', 'status' => 'attached']);
        $fallback = \Mockery::mock(SubdlSubtitleProvider::class);
        $fallback->shouldNotReceive('downloadBestMatch');

        $result = (new FilmohubSubtitleProvider($primary, $fallback))->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
            'John.Q.mp4',
            true,
        );

        $this->assertSame('attached', $result['status']);
    }

    public function test_existing_subtitle_is_reused_without_another_download(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/john-q.ar.srt', "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n");
        Http::preventStrayRequests();

        $result = app(Subf2mSubtitleProvider::class)->downloadBestMatch(
            'John Q',
            2002,
            'tt0251160',
            null,
            null,
            'movies/john-q',
        );

        $this->assertSame(['path' => 'movies/john-q.ar.srt', 'status' => 'attached'], $result);
    }

    private function searchResults(string $href, string $label): string
    {
        return '<div class="byTitle"><div class="search-result"><ul><li><div class="title"><a href="'.$href.'">'.$label.'</a></div></li></ul></div></div>';
    }

    private function titlePage(string $title, int $year, string $imdbId): string
    {
        return '<div class="subtitles byFilm"><div class="header"><h2>'.$title.' <a class="imdb" href="https://www.imdb.com/title/'.$imdbId.'">Imdb</a></h2><ul><li><strong>Year:</strong> '.$year.'</li></ul></div></div>';
    }

    private function subtitleList(
        string $release,
        string $uploader,
        string $detailPath,
        string $title = 'John Q.',
        int $year = 2002,
        string $imdbId = 'tt0251160',
    ): string {
        return '<div class="subtitles byFilm"><div class="header"><h2>'.$title.' <a class="imdb" href="https://www.imdb.com/title/'.$imdbId.'">Imdb</a></h2><ul><li><strong>Year:</strong> '.$year.'</li></ul></div></div><ul class="sublist larglist"><li class="item"><div class="col-info"><div><span class="language">Arabic</span><ul class="scrolllist"><li>'.$release.'</li></ul></div></div><div class="comment-col"><div><b>By <a href="/u/1">'.$uploader.'</a></b></div></div><a class="download icon-download" href="'.$detailPath.'"></a></li></ul>';
    }

    private function subtitleDetail(
        string $title,
        string $release,
        string $uploader,
        string $downloadPath = '/subtitles/john-q/arabic/2980592/download',
    ): string {
        return '<div class="subtitle"><div class="header"><h1><span itemprop="name">'.$title.'</span></h1><ul><li class="release"><strong>Release info:</strong><div>'.$release.'</div></li><li class="author"><a href="/u/1">'.$uploader.'</a></li><li><div class="download"><a class="button" href="'.$downloadPath.'">Download Arabic Subtitle</a></div></li></ul></div></div>';
    }

    /** @param array<string, string> $files */
    private function subtitleArchive(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'subf2m-test-');
        $archive = new ZipArchive;
        $this->assertNotFalse($path);
        $this->assertSame(true, $archive->open($path, ZipArchive::OVERWRITE));
        foreach ($files as $filename => $contents) {
            $archive->addFromString($filename, $contents);
        }
        $archive->close();
        $contents = file_get_contents($path);
        unlink($path);

        $this->assertIsString($contents);

        return $contents;
    }
}
