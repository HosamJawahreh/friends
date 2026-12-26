<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\SubtitleTrack;
use App\Models\User;
use App\Support\MediaSubtitleInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SubtitleSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(MediaSubtitleInspector::class)
            ->shouldReceive('inspect')
            ->zeroOrMoreTimes()
            ->andReturn([
                'status' => 'available',
                'format' => 'mov,mp4',
                'streams' => [],
                'burned_in_language' => null,
            ]);
    }

    public function test_users_can_search_select_and_download_the_selected_language(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'English',
                    'release_name' => 'A.Favorite.Movie.1080p',
                    'uploader' => 'Subtitle Curator',
                    'files' => [[
                        'file_name' => 'A.Favorite.Movie.en.srt',
                        'url' => 'https://dl.subdl.com/subtitle/123/456',
                    ]],
                ]],
            ]),
            'dl.subdl.com/subtitle/123/456' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nHello world\n",
            ),
        ]);
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $movie = $this->createMovie('A Favorite Movie');
        $search = $this->actingAs($user)
            ->getJson(route('movies.subtitle-search', $movie).'?language=en')
            ->assertOk()
            ->assertJsonPath('status', 'available')
            ->assertJsonPath('partial', true)
            ->assertJsonPath('results.0.language', 'English')
            ->assertJsonPath('results.0.language_code', 'en');
        $searchId = $search->json('search_id');

        $selection = $this->postJson(route('movies.subtitle-select', $movie), [
            'search_id' => $searchId,
            'candidate_index' => 0,
        ])->assertOk()
            ->assertJsonPath('track.language', 'en')
            ->assertJsonPath('track.language_name', 'English')
            ->assertJsonPath('track.label', 'English · A.Favorite.Movie.1080p');
        $trackId = $selection->json('track.id');
        $track = SubtitleTrack::query()->findOrFail($trackId);

        $this->postJson(route('movies.subtitle-select', $movie), [
            'search_id' => $searchId,
            'candidate_index' => 0,
        ])->assertOk()
            ->assertJsonPath('track.id', $trackId);

        $this->assertDatabaseHas('subtitle_tracks', [
            'id' => $trackId,
            'movie_id' => $movie->id,
            'language' => 'en',
            'language_name' => 'English',
            'provider' => 'SubDL',
            'uploader' => 'Subtitle Curator',
            'subtitle_format' => 'srt',
            'validation_status' => 'validated',
            'content_hash' => hash('sha256', "1\n00:00:01,000 --> 00:00:02,000\nHello world\n"),
        ]);
        $this->assertDatabaseCount('subtitle_tracks', 1);
        Storage::disk('local')->assertExists($track->disk_path);

        $playback = $this->get(route('movies.subtitle-tracks.show', [$movie, $track]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/vtt; charset=UTF-8');
        $this->assertStringContainsString("WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nHello world", $playback->getContent());

        $player = $this->actingAs($user)
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('value="track-'.$trackId.'"', false)
            ->assertSee('value="off"', false)
            ->assertSee('selected', false)
            ->assertDontSee('Play Options')
            ->assertDontSee('Download Options')
            ->assertDontSee('Download subtitle')
            ->assertDontSee('Available Versions')
            ->assertSee('data-subtitle-url="'.route('movies.subtitle-tracks.show', [$movie, $track]).'"', false)
            ->assertDontSee('<track kind="subtitles"', false);
        $playerHtml = $player->getContent();
        $selectionRowPosition = strpos($playerHtml, 'data-subtitle-selection-row');
        $actionsRowPosition = strpos($playerHtml, 'data-media-action-row');
        $findSubtitlePosition = strpos($playerHtml, 'data-subtitle-search-toggle');
        $this->assertIsInt($selectionRowPosition);
        $this->assertIsInt($actionsRowPosition);
        $this->assertIsInt($findSubtitlePosition);
        $this->assertTrue($selectionRowPosition < $findSubtitlePosition);
        $this->assertTrue($findSubtitlePosition < $actionsRowPosition);
        $this->assertSame(1, substr_count($playerHtml, 'data-subtitle-download'));
        $this->assertStringContainsString('href="'.route('movies.download', $movie).'?subtitle=off"', $playerHtml);
        $this->assertStringNotContainsString('data-subtitle-play', $playerHtml);
        $this->assertSame(1, substr_count($playerHtml, 'data-favorite-form'));
        $this->assertSame(2, substr_count($playerHtml, 'class="media-action-button '));
        $this->assertArrayNotHasKey('download_url', $selection->json('track'));

        $otherMovie = $this->createMovie('Another Movie');
        $this->get(route('movies.subtitle-tracks.show', [$otherMovie, $track]))
            ->assertNotFound();
    }

    public function test_additional_language_tracks_follow_original_arabic_and_share_one_video_asset(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [
                    [
                        'language' => 'Russian',
                        'release_name' => 'Shared.Movie.RU',
                        'files' => [[
                            'file_name' => 'Shared.Movie.ru.srt',
                            'url' => 'https://dl.subdl.com/subtitle/russian-track',
                        ]],
                    ],
                    [
                        'language' => 'English',
                        'release_name' => 'Shared.Movie.EN',
                        'files' => [[
                            'file_name' => 'Shared.Movie.en.srt',
                            'url' => 'https://dl.subdl.com/subtitle/english-track',
                        ]],
                    ],
                ],
            ]),
            'dl.subdl.com/subtitle/russian-track' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nПривет\n",
            ),
            'dl.subdl.com/subtitle/english-track' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nHello\n",
            ),
        ]);
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $movie = $this->createMovie('Shared Movie');
        $originalPath = 'movies/Shared.Movie.ar.srt';
        Storage::disk('local')->put($originalPath, "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n");
        $movie->update([
            'subtitle_path' => $originalPath,
            'subtitle_language' => 'ar',
        ]);
        $search = $this->actingAs($user)
            ->getJson(route('movies.subtitle-search', $movie).'?language=all')
            ->assertOk()
            ->assertJsonPath('results.0.language_code', 'ru')
            ->assertJsonPath('results.1.language_code', 'en');

        foreach ([0, 1] as $candidateIndex) {
            $this->postJson(route('movies.subtitle-select', $movie), [
                'search_id' => $search->json('search_id'),
                'candidate_index' => $candidateIndex,
            ])->assertOk();
        }

        $page = $this->get(route('movies.show', $movie))->assertOk();
        $html = $page->getContent();
        $russianTrack = $movie->subtitleTracks()->where('language', 'ru')->firstOrFail();
        $englishTrack = $movie->subtitleTracks()->where('language', 'en')->firstOrFail();
        $withoutSubtitlePosition = strpos($html, '<option value="off"');
        $originalArabicPosition = strpos($html, '<option value="legacy"');
        $russianPosition = strpos($html, '<option value="track-'.$russianTrack->id.'"');
        $englishPosition = strpos($html, '<option value="track-'.$englishTrack->id.'"');
        $findSubtitlePosition = strpos($html, 'data-subtitle-search-toggle');

        $this->assertIsInt($withoutSubtitlePosition);
        $this->assertIsInt($originalArabicPosition);
        $this->assertIsInt($russianPosition);
        $this->assertIsInt($englishPosition);
        $this->assertIsInt($findSubtitlePosition);
        $this->assertTrue($withoutSubtitlePosition < $originalArabicPosition);
        $this->assertTrue($originalArabicPosition < $russianPosition);
        $this->assertTrue($russianPosition < $englishPosition);
        $this->assertTrue($englishPosition < $findSubtitlePosition);
        $this->assertStringContainsString(
            'data-video-download-url="'.route('movies.download', $movie).'"',
            $html,
        );
        $this->assertStringContainsString('<source src="'.route('movies.stream', $movie).'" type="video/mp4">', $html);
        $this->assertDatabaseCount('movies', 1);
        $this->assertDatabaseCount('subtitle_tracks', 2);
    }

    public function test_qfilm_and_akwam_default_to_an_available_original_arabic_subtitle(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        foreach (['QFilm', 'Akwam'] as $provider) {
            $movie = $this->createMovie($provider.' Arabic Movie');
            $subtitlePath = 'movies/'.strtolower($provider).'-original.srt';
            Storage::disk('local')->put($subtitlePath, "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n");
            $movie->update([
                'subtitle_path' => $subtitlePath,
                'subtitle_language' => 'ar',
                'source_metadata' => [
                    'selected_provider' => $provider,
                    'original_language' => 'ar',
                ],
            ]);

            $html = $this->actingAs($user)
                ->get(route('movies.show', $movie))
                ->assertOk()
                ->getContent();

            $this->assertSame(1, preg_match('/<option value="legacy"[^>]*selected/', $html));
            $this->assertStringContainsString(
                '<track kind="subtitles" src="'.route('movies.subtitle', $movie).'" srclang="ar"',
                $html,
            );
        }
    }

    public function test_saved_subtitle_language_is_used_across_movies_and_episodes_with_provider_fallbacks(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $this->actingAs($user)
            ->patchJson(route('account.subtitle-preference.update'), ['language' => 'ru'])
            ->assertOk();

        $movie = $this->createMovie('Preferred Movie');
        $movieSubtitlePath = 'user-subtitles/movie/'.$movie->id.'/preferred.ru.srt';
        Storage::disk('local')->put(
            $movieSubtitlePath,
            "1\n00:00:01,000 --> 00:00:02,000\nПривет\n",
        );
        $movieTrack = $movie->subtitleTracks()->create([
            'language' => 'ru',
            'language_name' => 'Russian',
            'label' => 'Russian subtitles',
            'disk_path' => $movieSubtitlePath,
            'subtitle_format' => 'srt',
            'validation_status' => 'validated',
            'content_hash' => hash('sha256', "1\n00:00:01,000 --> 00:00:02,000\nПривет\n"),
        ]);

        $series = Series::factory()->create([
            'title' => 'Preferred Series',
            'slug' => 'preferred-series',
        ]);
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Preferred Episode',
            'filename' => 'Preferred.Series.S01E01.mp4',
            'disk_path' => 'series/preferred-series/Preferred.Series.S01E01.mp4',
            'is_available' => true,
        ]);
        $episodeSubtitlePath = 'user-subtitles/episode/'.$episode->id.'/preferred.ru.srt';
        Storage::disk('local')->put(
            $episodeSubtitlePath,
            "1\n00:00:01,000 --> 00:00:02,000\nПривет\n",
        );
        $episodeTrack = $episode->subtitleTracks()->create([
            'language' => 'ru',
            'language_name' => 'Russian',
            'label' => 'Russian subtitles',
            'disk_path' => $episodeSubtitlePath,
            'subtitle_format' => 'srt',
            'validation_status' => 'validated',
            'content_hash' => hash('sha256', "1\n00:00:01,000 --> 00:00:02,000\nПривет\n"),
        ]);

        $this->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('value="track-'.$movieTrack->id.'"', false)
            ->assertSee('<option value="track-'.$movieTrack->id.'"', false)
            ->assertSee('selected', false)
            ->assertSee('<track kind="subtitles" src="'.route('movies.subtitle-tracks.show', [$movie, $movieTrack]).'" srclang="ru"', false);

        $this->get(route('episodes.show', $episode))
            ->assertOk()
            ->assertSee('<option value="track-'.$episodeTrack->id.'"', false)
            ->assertSee('<track kind="subtitles" src="'.route('episodes.subtitle-tracks.show', [$episode, $episodeTrack]).'" srclang="ru"', false);

        $fallbackMovie = $this->createMovie('Preferred QFilm Movie');
        $arabicSubtitlePath = 'movies/preferred-qfilm.ar.srt';
        Storage::disk('local')->put(
            $arabicSubtitlePath,
            "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
        );
        $fallbackMovie->update([
            'subtitle_path' => $arabicSubtitlePath,
            'subtitle_language' => 'ar',
            'source_metadata' => ['selected_provider' => 'QFilm'],
        ]);

        $this->get(route('movies.show', $fallbackMovie))
            ->assertOk()
            ->assertSee('<option value="legacy"', false)
            ->assertSee('<track kind="subtitles" src="'.route('movies.subtitle', $fallbackMovie).'" srclang="ar"', false);

        $filmohubMovie = $this->createMovie('Preferred Filmohub Movie');
        $filmohubMovie->update([
            'subtitle_path' => $arabicSubtitlePath,
            'subtitle_language' => 'ar',
            'source_metadata' => ['selected_provider' => 'Filmohub'],
        ]);

        $filmohubHtml = $this->get(route('movies.show', $filmohubMovie))
            ->assertOk()
            ->getContent();
        $this->assertSame(1, preg_match('/<option value="legacy"[^>]*selected/', $filmohubHtml));
        $this->assertStringContainsString('Original (AR)', $filmohubHtml);
        $this->assertStringContainsString('<track kind="subtitles" src="'.route('movies.subtitle', $filmohubMovie).'" srclang="ar"', $filmohubHtml);
    }

    public function test_original_subtitles_default_for_each_source_but_audio_metadata_does_not(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        foreach (['QFilm', 'Akwam', 'Filmohub'] as $provider) {
            $movie = $this->createMovie($provider.' English Subtitle Movie');
            $subtitlePath = 'movies/'.strtolower($provider).'-original.en.srt';
            Storage::disk('local')->put($subtitlePath, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
            $movie->update([
                'subtitle_path' => $subtitlePath,
                'subtitle_language' => 'en',
                'source_metadata' => ['selected_provider' => $provider, 'original_language' => 'ar'],
            ]);
            if ($provider === 'QFilm') {
                $duplicateSubtitlePath = 'user-subtitles/movie/'.$movie->id.'/duplicate-english.srt';
                Storage::disk('local')->put(
                    $duplicateSubtitlePath,
                    "1\n00:00:01,000 --> 00:00:02,000\nDuplicate English\n",
                );
                $movie->subtitleTracks()->create([
                    'language' => 'eng',
                    'language_name' => 'English',
                    'label' => 'Duplicate English subtitle',
                    'disk_path' => $duplicateSubtitlePath,
                    'subtitle_format' => 'srt',
                    'validation_status' => 'validated',
                    'content_hash' => hash('sha256', "1\n00:00:01,000 --> 00:00:02,000\nDuplicate English\n"),
                ]);
            }

            $html = $this->actingAs($user)
                ->get(route('movies.show', $movie))
                ->assertOk()
                ->getContent();

            $this->assertSame(1, preg_match('/<option value="legacy"[^>]*selected/', $html));
            $this->assertStringContainsString('Original (EN)', $html);
            $this->assertStringContainsString('No Subtitles', $html);
            $this->assertStringContainsString(
                '<track kind="subtitles" src="'.route('movies.subtitle', $movie).'" srclang="en"',
                $html,
            );
            if ($provider === 'QFilm') {
                $this->assertSame(1, substr_count($html, 'data-subtitle-language="en"'));
            }
        }

        $movieWithoutOriginal = $this->createMovie('Arabic Audio Without Subtitle');
        $movieWithoutOriginal->update([
            'source_metadata' => [
                'selected_provider' => 'QFilm',
                'original_language' => 'ar',
            ],
        ]);
        $movieWithoutOriginalHtml = $this->get(route('movies.show', $movieWithoutOriginal))
            ->assertOk()
            ->getContent();
        $this->assertSame(1, preg_match('/<option value="off"[^>]*selected/', $movieWithoutOriginalHtml));
        $this->assertStringContainsString('Original (No Subtitle)', $movieWithoutOriginalHtml);
        $this->assertStringNotContainsString('<track kind="subtitles"', $movieWithoutOriginalHtml);

        $offSelectionHtml = $this->withSession(['selected_subtitle_choice' => 'off'])
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->getContent();
        $this->assertSame(1, preg_match('/<option value="off"[^>]*selected/', $offSelectionHtml));
        $this->assertStringNotContainsString('<track kind="subtitles"', $offSelectionHtml);
        $this->assertStringContainsString(
            'href="'.route('movies.download', $movie).'?subtitle=off"',
            $offSelectionHtml,
        );
    }

    public function test_english_original_subtitles_are_selected_for_movie_and_episode_playback(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $movie = $this->createMovie('Original English Movie');
        $movieSubtitlePath = 'movies/original-english.srt';
        Storage::disk('local')->put($movieSubtitlePath, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $movie->update([
            'subtitle_path' => $movieSubtitlePath,
            'subtitle_language' => 'eng',
        ]);

        $movieHtml = $this->actingAs($user)
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, preg_match('/<option value="legacy"[^>]*selected/', $movieHtml));
        $this->assertStringContainsString('Original (EN)', $movieHtml);
        $this->assertStringContainsString(
            '<track kind="subtitles" src="'.route('movies.subtitle', $movie).'" srclang="en" label="English" data-subtitle-choice="legacy" default>',
            $movieHtml,
        );

        $series = Series::factory()->create([
            'title' => 'Original English Series',
            'slug' => 'original-english-series',
        ]);
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'filename' => 'Original.English.Series.S01E01.mp4',
            'disk_path' => 'series/original-english-series/episode.mp4',
            'subtitle_path' => 'series/original-english-series/episode.en.srt',
            'subtitle_language' => 'en',
            'is_available' => true,
        ]);
        Storage::disk('local')->put($episode->subtitle_path, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        $episodeHtml = $this->actingAs($user)
            ->get(route('episodes.show', $episode))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, preg_match('/<option value="legacy"[^>]*selected/', $episodeHtml));
        $this->assertStringContainsString('Original (EN)', $episodeHtml);
        $this->assertStringContainsString(
            '<track kind="subtitles" src="'.route('episodes.subtitle', $episode).'" srclang="en" label="English" data-subtitle-choice="legacy" default>',
            $episodeHtml,
        );
    }

    public function test_episode_search_uses_series_metadata_and_filters_episode_and_release_mismatches(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [
                    [
                        'language' => 'English',
                        'season' => 1,
                        'episode' => 2,
                        'release_name' => 'Sherlock.S01E02.720p.WEB-DL.x264',
                        'files' => [[
                            'file_name' => 'Sherlock.S01E02.en.srt',
                            'url' => 'https://dl.subdl.com/subtitle/episode-match',
                        ]],
                    ],
                    [
                        'language' => 'English',
                        'season' => 1,
                        'episode' => 2,
                        'release_name' => 'Sherlock.S01E02.1080p.WEB-DL.x264',
                        'files' => [[
                            'file_name' => 'Sherlock.S01E02.wrong-release.srt',
                            'url' => 'https://dl.subdl.com/subtitle/wrong-release',
                        ]],
                    ],
                    [
                        'language' => 'English',
                        'season' => 1,
                        'episode' => 1,
                        'release_name' => 'Sherlock.S01E01.720p.WEB-DL.x264',
                        'files' => [[
                            'file_name' => 'Sherlock.S01E01.wrong-episode.srt',
                            'url' => 'https://dl.subdl.com/subtitle/wrong-episode',
                        ]],
                    ],
                ],
            ]),
        ]);
        Http::preventStrayRequests();

        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
        ]);
        SeriesImport::factory()->create([
            'series_id' => $series->id,
            'source_metadata' => [
                'year' => 2010,
                'imdb_id' => 'tt1475582',
            ],
        ]);
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 2,
            'title' => 'The Blind Banker',
            'filename' => 'Sherlock.S01E02.720p.WEB-DL.x264.mp4',
            'disk_path' => 'series/sherlock/Season 01/Sherlock.S01E02.720p.WEB-DL.x264.mp4',
            'is_available' => true,
        ]);

        $this->actingAs(User::factory()->create())
            ->getJson(route('episodes.subtitle-search', $episode).'?language=en')
            ->assertOk()
            ->assertJsonPath('status', 'available')
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.language_code', 'en')
            ->assertJsonPath('results.0.filename', 'Sherlock.S01E02.en.srt');

        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);

            return ($parameters['film_name'] ?? null) === 'Sherlock'
                && ($parameters['year'] ?? null) === '2010'
                && ($parameters['imdb_id'] ?? null) === 'tt1475582'
                && ($parameters['type'] ?? null) === 'tv'
                && ($parameters['season_number'] ?? null) === '1'
                && ($parameters['episode_number'] ?? null) === '2';
        });
    }

    public function test_a_language_is_not_saved_twice_for_different_provider_tracks(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        $firstSubtitleContents = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        $secondSubtitleContents = "1\n00:00:01,000 --> 00:00:02,000\nHi there\n";
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [
                    [
                        'language' => 'English',
                        'release_name' => 'Release.One',
                        'files' => [[
                            'file_name' => 'Release.One.en.srt',
                            'url' => 'https://dl.subdl.com/subtitle/release-one',
                        ]],
                    ],
                    [
                        'language' => 'English',
                        'release_name' => 'Release.Two',
                        'files' => [[
                            'file_name' => 'Release.Two.en.srt',
                            'url' => 'https://dl.subdl.com/subtitle/release-two',
                        ]],
                    ],
                ],
            ]),
            'dl.subdl.com/subtitle/release-one' => Http::response($firstSubtitleContents),
            'dl.subdl.com/subtitle/release-two' => Http::response($secondSubtitleContents),
        ]);
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $movie = $this->createMovie('Shared Movie');
        $search = $this->actingAs($user)
            ->getJson(route('movies.subtitle-search', $movie).'?language=all')
            ->assertOk();
        $firstSelection = $this->postJson(route('movies.subtitle-select', $movie), [
            'search_id' => $search->json('search_id'),
            'candidate_index' => 0,
        ])->assertOk();
        $secondSelection = $this->postJson(route('movies.subtitle-select', $movie), [
            'search_id' => $search->json('search_id'),
            'candidate_index' => 1,
        ])->assertOk();

        $this->assertSame($firstSelection->json('track.id'), $secondSelection->json('track.id'));
        $this->assertDatabaseCount('subtitle_tracks', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles('user-subtitles/movie/'.$movie->id));
    }

    public function test_unvalidated_tracks_are_not_displayed_or_served(): void
    {
        Storage::fake('local');
        $path = 'user-subtitles/movie/invalid-track.srt';
        Storage::disk('local')->put($path, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $movie = $this->createMovie('Unvalidated Movie');
        $track = $movie->subtitleTracks()->create([
            'language' => 'en',
            'label' => 'English subtitles',
            'disk_path' => $path,
            'validation_status' => 'pending',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('data-subtitle-choice="off"', false)
            ->assertDontSee('data-subtitle-choice="track-'.$track->id.'"', false);
        $this->get(route('movies.subtitle-tracks.show', [$movie, $track]))
            ->assertNotFound();
    }

    public function test_search_tokens_cannot_be_used_by_another_user_or_for_another_movie(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'English',
                    'files' => [[
                        'file_name' => 'subtitle.srt',
                        'url' => 'https://dl.subdl.com/subtitle/123/456',
                    ]],
                ]],
            ]),
        ]);
        Http::preventStrayRequests();

        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $movie = $this->createMovie('A Favorite Movie');
        $otherMovie = $this->createMovie('Another Movie');
        $search = $this->actingAs($owner)
            ->getJson(route('movies.subtitle-search', $movie).'?language=en')
            ->assertOk();
        $payload = [
            'search_id' => $search->json('search_id'),
            'candidate_index' => 0,
        ];

        $this->actingAs($otherUser)
            ->postJson(route('movies.subtitle-select', $movie), $payload)
            ->assertNotFound();

        $this->actingAs($owner)
            ->postJson(route('movies.subtitle-select', $otherMovie), $payload)
            ->assertNotFound();
    }

    public function test_search_requires_authentication_and_rejects_an_unsupported_language(): void
    {
        Http::preventStrayRequests();
        $movie = $this->createMovie('A Favorite Movie');

        $this->getJson(route('movies.subtitle-search', $movie).'?language=en')
            ->assertUnauthorized();

        $this->actingAs(User::factory()->create())
            ->getJson(route('movies.subtitle-search', $movie).'?language=xx')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('language');
    }

    public function test_search_returns_a_service_unavailable_response_when_no_provider_is_configured(): void
    {
        config([
            'services.subdl.api_key' => null,
            'services.subsource.api_key' => null,
        ]);
        Http::preventStrayRequests();
        $movie = $this->createMovie('A Favorite Movie');

        $this->actingAs(User::factory()->create())
            ->getJson(route('movies.subtitle-search', $movie).'?language=en')
            ->assertServiceUnavailable()
            ->assertJson([
                'status' => 'not_configured',
                'message' => 'Subtitle providers are not configured.',
            ]);
    }

    public function test_unified_search_returns_four_languages_and_prefers_the_subsource_arabic_match(): void
    {
        config([
            'services.subsource.api_key' => 'test-subsource-key',
            'services.subdl.api_key' => 'test-subdl-key',
            'services.subtitle_search.providers.subtitlecat.enabled' => false,
            'services.subtitle_search.providers.subsource.minimum_interval_ms' => 0,
            'services.subtitle_search.providers.subdl.minimum_interval_ms' => 0,
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response([
                'success' => true,
                'data' => [[
                    'movieId' => 4001,
                    'title' => 'Shared Movie',
                    'type' => 'movie',
                    'season' => null,
                    'subtitleCount' => 1,
                ]],
            ]),
            'api.subsource.net/api/v1/subtitles*' => Http::response([
                'success' => true,
                'data' => [[
                    'subtitleId' => 401,
                    'movieId' => 4001,
                    'language' => 'arabic',
                    'releaseInfo' => ['Shared.Movie.1080p'],
                    'fileName' => 'Shared.Movie.ar.srt',
                    'hearingImpaired' => false,
                ]],
                'pagination' => ['page' => 1, 'pages' => 1],
            ]),
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [
                    ['language' => 'Arabic', 'release_name' => 'Shared.Movie.1080p', 'files' => [[
                        'file_name' => 'Shared.Movie.ar.srt',
                        'url' => 'https://dl.subdl.com/subtitle/shared-ar',
                    ]]],
                    ['language' => 'English', 'release_name' => 'Shared.Movie.1080p', 'files' => [[
                        'file_name' => 'Shared.Movie.en.srt',
                        'url' => 'https://dl.subdl.com/subtitle/shared-en',
                    ]]],
                    ['language' => 'Russian', 'release_name' => 'Shared.Movie.1080p', 'files' => [[
                        'file_name' => 'Shared.Movie.ru.srt',
                        'url' => 'https://dl.subdl.com/subtitle/shared-ru',
                    ]]],
                    ['language' => 'Turkish', 'release_name' => 'Shared.Movie.1080p', 'files' => [[
                        'file_name' => 'Shared.Movie.tr.srt',
                        'url' => 'https://dl.subdl.com/subtitle/shared-tr',
                    ]]],
                ],
            ]),
        ]);
        Http::preventStrayRequests();

        $movie = $this->createMovie('Shared Movie');
        $results = $this->actingAs(User::factory()->create())
            ->getJson(route('movies.subtitle-search', $movie).'?language=all')
            ->assertOk()
            ->assertJsonPath('status', 'available')
            ->json('results');

        $this->assertSame(['ar', 'en', 'ru', 'tr'], array_column($results, 'language_code'));
        $this->assertSame('SubSource', $results[0]['provider']);
        Http::assertSentCount(3);
    }

    public function test_subtitlecat_machine_translation_is_labeled_in_search_and_saved_track(): void
    {
        config([
            'services.subsource.api_key' => null,
            'services.subdl.api_key' => null,
            'services.subtitle_search.providers.subsource.enabled' => false,
            'services.subtitle_search.providers.subdl.enabled' => false,
            'services.subtitle_search.providers.subtitlecat.enabled' => true,
            'services.subtitle_search.providers.subtitlecat.minimum_interval_ms' => 0,
        ]);
        Storage::fake('local');
        Http::fake([
            'www.subtitlecat.com/index.php*' => Http::response(
                '<div class="result"><a href="/subs/blue-elephant-2014.html">The Blue Elephant (2014)</a></div>',
            ),
            'www.subtitlecat.com/subs/blue-elephant-2014.html' => Http::response(
                '<p>Arabic subtitle translated from English</p><a id="download_ar" href="/subs/blue-elephant-2014.ar.srt">Arabic</a>',
            ),
            'www.subtitlecat.com/subs/blue-elephant-2014.ar.srt' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
            ),
        ]);
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $movie = $this->createMovie('The Blue Elephant');
        $movie->update(['source_metadata' => ['year' => 2014]]);
        $search = $this->actingAs($user)
            ->getJson(route('movies.subtitle-search', $movie).'?language=ar')
            ->assertOk()
            ->assertJsonPath('results.0.provider', 'SubtitleCat')
            ->assertJsonPath('results.0.translation_type', 'machine_translated');

        $selected = $this->postJson(route('movies.subtitle-select', $movie), [
            'search_id' => $search->json('search_id'),
            'candidate_index' => 0,
        ])->assertOk()
            ->assertJsonPath('track.translation_type', 'machine_translated');

        $this->assertDatabaseHas('subtitle_tracks', [
            'id' => $selected->json('track.id'),
            'provider' => 'SubtitleCat',
            'translation_type' => 'machine_translated',
            'validation_status' => 'validated',
        ]);
        $this->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('MACHINE TRANSLATED');
        Http::assertSentCount(3);
    }

    public function test_selecting_an_arabic_subtitle_does_not_add_a_duplicate_overlay_for_burned_in_arabic(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'Arabic',
                    'release_name' => 'Burned.In.Movie.1080p',
                    'files' => [[
                        'file_name' => 'Burned.In.Movie.ar.srt',
                        'url' => 'https://dl.subdl.com/subtitle/arabic/overlay',
                    ]],
                ]],
            ]),
        ]);
        Http::preventStrayRequests();
        $this->mock(MediaSubtitleInspector::class)
            ->shouldReceive('inspect')
            ->once()
            ->andReturn([
                'status' => 'available',
                'format' => 'mov,mp4',
                'streams' => [],
                'burned_in_language' => 'ar',
            ]);

        $movie = $this->createMovie('Burned In Movie');
        $user = User::factory()->create();
        $search = $this->actingAs($user)
            ->getJson(route('movies.subtitle-search', $movie).'?language=ar')
            ->assertOk()
            ->assertJsonPath('status', 'available')
            ->assertJsonPath('results.0.language_code', 'ar');

        $this->postJson(route('movies.subtitle-select', $movie), [
            'search_id' => $search->json('search_id'),
            'candidate_index' => 0,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('candidate')
            ->assertJsonPath(
                'errors.candidate.0',
                'The Arabic subtitle is burned into the video image and cannot be safely overlaid again.',
            );

        $this->assertDatabaseCount('subtitle_tracks', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function createMovie(string $title): Movie
    {
        return Movie::query()->create([
            'title' => $title,
            'filename' => str_replace(' ', '.', $title).'.mp4',
            'disk_path' => 'movies/'.str_replace(' ', '.', $title).'.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);
    }
}
