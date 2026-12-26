<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\SubtitleTrack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SubtitleSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_search_select_play_and_download_a_subtitle_sidecar(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response([
                'subtitles' => [[
                    'language' => 'English',
                    'release_name' => 'A.Favorite.Movie.1080p',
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
            ->assertJsonPath('results.0.language', 'English');
        $searchId = $search->json('search_id');

        $selection = $this->postJson(route('movies.subtitle-select', $movie), [
            'search_id' => $searchId,
            'candidate_index' => 0,
        ])->assertOk()
            ->assertJsonPath('track.language', 'en')
            ->assertJsonPath('track.label', 'English · A.Favorite.Movie.1080p');
        $trackId = $selection->json('track.id');
        $track = SubtitleTrack::query()->findOrFail($trackId);

        $this->assertDatabaseHas('subtitle_tracks', [
            'id' => $trackId,
            'movie_id' => $movie->id,
            'language' => 'en',
            'provider' => 'SubDL',
        ]);
        Storage::disk('local')->assertExists($track->disk_path);

        $playback = $this->get(route('movies.subtitle-tracks.show', [$movie, $track]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/vtt; charset=UTF-8');
        $this->assertStringContainsString("WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nHello world", $playback->getContent());

        $download = $this->get(route('movies.subtitle-tracks.download', [$movie, $track]))
            ->assertOk()
            ->assertHeaderMissing('Content-Length')
            ->assertHeaderMissing('X-LiteSpeed-Location')
            ->assertHeaderMissing('X-Sendfile')
            ->assertStreamedContent("1\n00:00:01,000 --> 00:00:02,000\nHello world\n");
        $this->assertStringContainsString('attachment;', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.srt', (string) $download->headers->get('Content-Disposition'));

        $player = $this->actingAs($user)
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('data-subtitle-choice="track-'.$trackId.'"', false)
            ->assertSee('aria-pressed="true"', false)
            ->assertSee('<track kind="subtitles" src="'.route('movies.subtitle-tracks.show', [$movie, $track]).'" srclang="en" label="English · A.Favorite.Movie.1080p" default>', false);
        $playerHtml = $player->getContent();
        $downloadPosition = strpos($playerHtml, 'aria-label="Download video"');
        $favoritePosition = strpos($playerHtml, 'data-favorite-form');
        $selectedSubtitlePosition = strpos($playerHtml, 'data-subtitle-choice="track-'.$trackId.'"');
        $noSubtitlesPosition = strpos($playerHtml, 'data-subtitle-choice="off"');
        $findSubtitlePosition = strpos($playerHtml, 'data-subtitle-search-toggle');
        $this->assertIsInt($downloadPosition);
        $this->assertIsInt($favoritePosition);
        $this->assertIsInt($selectedSubtitlePosition);
        $this->assertIsInt($noSubtitlesPosition);
        $this->assertIsInt($findSubtitlePosition);
        $this->assertTrue($downloadPosition < $favoritePosition);
        $this->assertTrue($favoritePosition < $selectedSubtitlePosition);
        $this->assertTrue($selectedSubtitlePosition < $noSubtitlesPosition);
        $this->assertTrue($noSubtitlesPosition < $findSubtitlePosition);

        $otherMovie = $this->createMovie('Another Movie');
        $this->get(route('movies.subtitle-tracks.show', [$otherMovie, $track]))
            ->assertNotFound();
        $this->get(route('movies.subtitle-tracks.download', [$otherMovie, $track]))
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
                'message' => 'Alternate subtitle search is not configured.',
            ]);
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
