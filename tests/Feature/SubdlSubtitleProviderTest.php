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
            'api.subdl.com/api/v1/subtitles*' => Http::response([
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
            ], 200),
            'dl.subdl.com/subtitle/123/456' => Http::response(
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
        );

        $this->assertSame([
            'path' => 'series/sherlock/Season 01/Sherlock.S01E02.720p.ar.srt',
            'status' => 'attached',
        ], $result);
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
        );

        $this->assertSame(['path' => null, 'status' => 'no_match'], $result);
        Http::assertSentCount(1);
    }
}
