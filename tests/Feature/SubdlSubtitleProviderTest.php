<?php

namespace Tests\Feature;

use App\Support\SubdlSubtitleProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SubdlSubtitleProviderTest extends TestCase
{
    public function test_downloads_an_exact_arabic_episode_match_to_private_storage(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::sequence()
                ->pushStatus(503)
                ->push([
                    'subtitles' => [[
                        'language' => 'Arabic',
                        'season' => 1,
                        'episode' => 2,
                        'release_name' => 'Sherlock.S01E02.720p.BluRay',
                        'hi' => false,
                        'num_downloads' => 20,
                        'files' => [[
                            'file_name' => 'Sherlock.S01E02.ar.srt',
                            'url' => 'https://dl.subdl.com/subtitle/123/456',
                        ]],
                    ]],
                ]),
            'dl.subdl.com/subtitle/123/456' => Http::sequence()
                ->pushStatus(503)
                ->push(
                    "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                    200,
                    ['Content-Type' => 'text/plain; charset=UTF-8'],
                ),
        ]);
        Http::preventStrayRequests();

        $result = app(SubdlSubtitleProvider::class)->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02.720p',
            'Sherlock.S01E02.720p.BluRay.x264.mp4',
        );

        $this->assertSame('series/sherlock/Season 01/Sherlock.S01E02.720p.ar.srt', $result['path']);
        $this->assertSame('attached', $result['status']);
        $this->assertSame('SubDL', $result['metadata']['provider']);
        $this->assertSame('Sherlock.S01E02.720p.BluRay', $result['metadata']['release']);
        Storage::disk('local')->assertExists($result['path']);
        $this->assertStringContainsString('مرحبا', Storage::disk('local')->get($result['path']));
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);

            return str_starts_with($request->url(), 'https://api.subdl.com/api/v1/subtitles')
                && ($parameters['api_key'] ?? null) === 'test-subdl-key'
                && ($parameters['season_number'] ?? null) === '1'
                && ($parameters['episode_number'] ?? null) === '2'
                && ! $request->hasHeader('X-API-Key');
        });
        Http::assertSentCount(4);
    }

    public function test_wrong_episode_results_are_not_downloaded(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'Arabic',
                    'season' => 1,
                    'episode' => 1,
                    'release_name' => 'Sherlock.S01E01',
                    'files' => [[
                        'file_name' => 'Sherlock.S01E01.srt',
                        'url' => 'https://dl.subdl.com/subtitle/123/wrong-episode',
                    ]],
                ]],
            ], 200),
        ]);
        Http::preventStrayRequests();

        $result = app(SubdlSubtitleProvider::class)->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
            'Sherlock.S01E02.720p.BluRay.x264.mp4',
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        Http::assertSentCount(1);
    }

    public function test_converts_a_windows_1256_arabic_subtitle_to_valid_utf8(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        $contents = base64_decode(file_get_contents(base_path('tests/Fixtures/Subtitles/windows-1256.srt.base64')), true);
        $this->assertIsString($contents);
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'Arabic',
                    'season' => 1,
                    'episode' => 2,
                    'release_name' => 'Sherlock.S01E02.720p.BluRay',
                    'files' => [[
                        'file_name' => 'Sherlock.S01E02.srt',
                        'url' => 'https://dl.subdl.com/subtitle/cp1256',
                    ]],
                ]],
            ]),
            'dl.subdl.com/subtitle/cp1256' => Http::response($contents),
        ]);
        Http::preventStrayRequests();

        $result = app(SubdlSubtitleProvider::class)->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
            'Sherlock.S01E02.720p.BluRay.x264.mp4',
        );

        $saved = Storage::disk('local')->get($result['path']);
        $this->assertSame('attached', $result['status']);
        $this->assertTrue(mb_check_encoding($saved, 'UTF-8'));
        $this->assertStringContainsString('مرحبا بالعالم', $saved);
    }

    public function test_prefers_a_subtitle_matching_the_selected_release_name(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [
                    [
                        'language' => 'Arabic',
                        'season' => 1,
                        'episode' => 2,
                        'release_name' => 'Sherlock.S01E02.1080p.WEB-DL',
                        'num_downloads' => 50000,
                        'files' => [[
                            'file_name' => 'Sherlock.S01E02.1080p.WEB-DL.srt',
                            'url' => 'https://dl.subdl.com/subtitle/wrong-release',
                        ]],
                    ],
                    [
                        'language' => 'Arabic',
                        'season' => 1,
                        'episode' => 2,
                        'release_name' => 'Sherlock.S01E02.720p.BluRay',
                        'num_downloads' => 1,
                        'files' => [[
                            'file_name' => 'Sherlock.S01E02.720p.BluRay.srt',
                            'url' => 'https://dl.subdl.com/subtitle/selected-release',
                        ]],
                    ],
                ],
            ]),
            'dl.subdl.com/subtitle/selected-release' => Http::response(
                file_get_contents(base_path('tests/Fixtures/Subtitles/utf-8.srt')),
            ),
        ]);
        Http::preventStrayRequests();

        $result = app(SubdlSubtitleProvider::class)->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
            'Sherlock.S01E02.720p.BluRay.x264.mp4',
        );

        $this->assertSame('Sherlock.S01E02.720p.BluRay', $result['metadata']['release']);
        $this->assertSame('attached', $result['status']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://dl.subdl.com/subtitle/selected-release');
    }

    public function test_does_not_download_a_subtitle_without_matching_release_details(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'Arabic',
                    'season' => 1,
                    'episode' => 2,
                    'release_name' => 'Sherlock.S01E02',
                    'files' => [[
                        'file_name' => 'Sherlock.S01E02.srt',
                        'url' => 'https://dl.subdl.com/subtitle/unmatched-release',
                    ]],
                ]],
            ]),
            'dl.subdl.com/subtitle/unmatched-release' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
            ),
        ]);
        Http::preventStrayRequests();

        $result = app(SubdlSubtitleProvider::class)->downloadBestMatch(
            'Sherlock',
            2010,
            'tt1475582',
            1,
            2,
            'series/sherlock/Season 01/Sherlock.S01E02',
            'Sherlock.S01E02.720p.BluRay.x264.mp4',
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        Http::assertSentCount(1);
    }
}
