<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\User;
use App\Support\MediaSubtitleInspector;
use App\Support\PrivateMediaLibrary;
use App\Support\SubtitleAwareMediaDownload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PlaybackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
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

    public function test_authenticated_users_can_request_a_video_byte_range(): void
    {
        $episode = $this->episodeWithFile('0123456789');

        $this->actingAs(User::factory()->create())
            ->withHeader('Range', 'bytes=2-5')
            ->get(route('episodes.stream', $episode))
            ->assertStatus(206)
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Content-Range', 'bytes 2-5/10')
            ->assertHeader('Content-Length', '4')
            ->assertHeader('X-Accel-Buffering', 'no')
            ->assertHeaderMissing('X-LiteSpeed-Location')
            ->assertHeaderMissing('X-Sendfile')
            ->assertStreamedContent('2345');
    }

    public function test_open_ended_episode_ranges_return_a_bounded_chunk(): void
    {
        $maxRangeSize = 8 * 1024 * 1024;
        $episode = $this->episodeWithFile(str_repeat('x', $maxRangeSize + 64));

        $this->actingAs(User::factory()->create())
            ->withHeader('Range', 'bytes=0-')
            ->get(route('episodes.stream', $episode))
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-8388607/8388672')
            ->assertHeader('Content-Length', '8388608');
    }

    public function test_invalid_video_ranges_return_416(): void
    {
        $episode = $this->episodeWithFile('0123456789');

        $this->actingAs(User::factory()->create())
            ->withHeader('Range', 'bytes=20-30')
            ->get(route('episodes.stream', $episode))
            ->assertStatus(416)
            ->assertHeader('Content-Range', 'bytes */10');
    }

    public function test_the_video_stream_requires_an_authenticated_session(): void
    {
        $episode = $this->episodeWithFile('0123456789');

        $this->get(route('episodes.stream', $episode))
            ->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_download_the_original_episode_file(): void
    {
        $episode = $this->episodeWithFile('original episode bytes');
        $response = app(PrivateMediaLibrary::class)->download(
            $episode->disk_path,
            'friends-s01e01-episode-1.mp4',
            'video/mp4',
        );
        $this->mock(SubtitleAwareMediaDownload::class)
            ->shouldReceive('download')
            ->once()
            ->withArgs(fn ($requestedEpisode, string $selection, string $filename): bool => $requestedEpisode instanceof Episode
                && $requestedEpisode->is($episode)
                && $selection === 'off'
                && $filename === 'friends-s01e01-episode-1')
            ->andReturn($response);

        $download = $this->actingAs(User::factory()->create())
            ->get(route('episodes.download', $episode))
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeaderMissing('Content-Length')
            ->assertHeaderMissing('X-LiteSpeed-Location')
            ->assertHeaderMissing('X-Sendfile')
            ->assertStreamedContent('original episode bytes');

        $this->assertStringContainsString(
            'attachment; filename=friends-s01e01-episode-1.mp4',
            (string) $download->headers->get('Content-Disposition'),
        );
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $download->headers->get('Cache-Control'));
    }

    public function test_authenticated_users_receive_private_episode_posters(): void
    {
        $episode = $this->episodeWithFile('0123456789');
        $posterPath = 'friends/Season 01/Friends.S01E01.sample.poster.webp';

        Storage::disk('local')->put(
            $posterPath,
            File::get(public_path('images/hero/central-perk-cafe.webp')),
        );

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.poster', $episode))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_episode_poster_route_uses_only_existing_webp_sidecars(): void
    {
        $episode = $this->episodeWithFile('0123456789');
        $posterPath = 'friends/Season 01/Friends.S01E01.sample.poster.png';
        $poster = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l0cAAAAASUVORK5CYII=', true);
        Storage::disk('local')->put($posterPath, $poster);

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.poster', $episode))
            ->assertRedirect(asset('images/seasons/season-01.jpg'));
    }

    public function test_episode_posters_require_an_authenticated_session(): void
    {
        $episode = $this->episodeWithFile('0123456789');

        $this->get(route('episodes.poster', $episode))
            ->assertRedirect(route('login'));
    }

    public function test_missing_episode_posters_fall_back_to_the_season_artwork(): void
    {
        $episode = $this->episodeWithFile('0123456789');

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.poster', $episode))
            ->assertRedirect(asset('images/seasons/season-01.jpg'));
    }

    public function test_non_friends_episode_posters_use_the_cinematic_placeholder(): void
    {
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
        ]);
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The Premiere',
            'filename' => 'The.Sample.Show.S01E01.mp4',
            'disk_path' => 'series/the-sample-show/Season 01/The.Sample.Show.S01E01.mp4',
            'is_available' => true,
        ]);
        Storage::disk('local')->put(
            'series/the-sample-show/Season 01/The.Sample.Show.S01E01.poster.webp',
            File::get(public_path('images/hero/central-perk-cafe.webp')),
        );

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.poster', $episode))
            ->assertRedirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
    }

    public function test_non_friends_episode_player_uses_the_shared_background(): void
    {
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
        ]);
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The Premiere',
            'filename' => 'The.Sample.Show.S01E01.mp4',
            'disk_path' => 'series/the-sample-show/Season 01/The.Sample.Show.S01E01.mp4',
            'is_available' => true,
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.show', $episode))
            ->assertOk()
            ->assertSee('poster="'.asset('images/backgrounds/non-friends-player-background.webp').'"', false)
            ->assertSee('data-subtitle-style="default"', false)
            ->assertDontSee(route('episodes.poster', $episode), false);
    }

    public function test_filmohub_series_uses_the_filmohub_subtitle_presentation(): void
    {
        $subtitlePath = 'series/the-sample-show/Season 01/The.Premiere.ar.srt';
        Storage::disk('local')->put($subtitlePath, "1\n00:00:01,000 --> 00:00:02,500\nمرحبا\n");
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
        ]);
        SeriesImport::factory()->for($series)->create([
            'source_url' => 'https://www.filmohub.com/foreign/tv/the-sample-show',
        ]);
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The Premiere',
            'filename' => 'The.Sample.Show.S01E01.mp4',
            'disk_path' => 'series/the-sample-show/Season 01/The.Sample.Show.S01E01.mp4',
            'subtitle_path' => $subtitlePath,
            'subtitle_language' => 'ar',
            'is_available' => true,
        ]);

        $player = $this->actingAs(User::factory()->create())
            ->get(route('episodes.show', $episode))
            ->assertOk()
            ->assertSee('data-subtitle-style="filmohub"', false)
            ->assertSee('<option value="legacy"', false)
            ->assertSee('Arabic')
            ->assertDontSee('Original (AR)')
            ->assertSee('Original (No Subtitle)')
            ->assertSee('<option value="legacy"', false)
            ->assertDontSee('<track kind="subtitles"', false);
        $this->assertSame(1, preg_match('/<option value="off"[^>]*selected/', $player->getContent()));
    }

    public function test_unavailable_episode_posters_return_not_found(): void
    {
        $episode = $this->episodeWithFile('0123456789');
        $episode->update(['is_available' => false]);

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.poster', $episode))
            ->assertNotFound();
    }

    public function test_the_player_page_uses_the_private_stream_route(): void
    {
        $episode = $this->episodeWithFile('0123456789');

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.show', $episode))
            ->assertOk()
            ->assertSee(route('episodes.stream', $episode))
            ->assertSee('poster="'.route('episodes.poster', $episode).'"', false)
            ->assertSee('id="video-frame"', false)
            ->assertDontSee('player-tap-glyph', false)
            ->assertDontSee('data-autoplay="1"', false)
            ->assertSee('playsinline preload="metadata"', false)
            ->assertSee('id="tap-backward"', false)
            ->assertSee('id="tap-forward"', false)
            ->assertDontSee('id="skip-backward"', false)
            ->assertDontSee('id="skip-forward"', false)
            ->assertSee('class="video-frame is-paused"', false)
            ->assertSee('id="center-play"', false)
            ->assertSee('class="video-loading-dots"', false)
            ->assertSee('id="video-loading" role="status" aria-label="Loading video" hidden', false)
            ->assertSee('class="video-loading-message" hidden', false)
            ->assertDontSee('Getting your episode ready')
            ->assertSee('id="video-seek"', false)
            ->assertSee('id="brightness-toggle"', false)
            ->assertSee('id="brightness-level"', false)
            ->assertDontSee('up-next-panel', false)
            ->assertDontSee('id="up-next-overlay"', false)
            ->assertDontSee('id="episode-player" controls', false)
            ->assertDontSee('id="captions-toggle"', false)
            ->assertSee('data-subtitle-choice="off"', false)
            ->assertSee('Find Another Language')
            ->assertSee('data-subtitle-download', false)
            ->assertSee('Episode 1');
    }

    public function test_next_episode_link_uses_normal_navigation(): void
    {
        $episode = $this->episodeWithFile('current episode', null, 5, 1, 'Current episode');
        $nextEpisode = $this->episodeWithFile('next episode', null, 5, 2, 'Next episode');
        $nextEpisodeUrl = route('episodes.show', ['episode' => $nextEpisode]);

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.show', $episode))
            ->assertOk()
            ->assertSee('data-next-url="'.$nextEpisodeUrl.'"', false)
            ->assertSee('href="'.$nextEpisodeUrl.'"', false)
            ->assertSee('id="up-next-overlay" hidden', false)
            ->assertSee('id="up-next-title"', false)
            ->assertSee('Next episode')
            ->assertSee('data-up-next-cancel', false);

        $this->get($nextEpisodeUrl)
            ->assertOk()
            ->assertDontSee('data-autoplay="1"', false);
    }

    public function test_series_navigation_stays_within_the_current_series(): void
    {
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
        ]);
        $otherSeries = Series::factory()->create([
            'title' => 'Another Show',
            'slug' => 'another-show',
        ]);
        $currentEpisode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The Premiere',
            'filename' => 'The.Sample.Show.S01E01.mp4',
            'disk_path' => 'series/the-sample-show/Season 01/The.Sample.Show.S01E01.mp4',
            'is_available' => true,
        ]);
        $nextEpisode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 2,
            'title' => 'Second Episode',
            'filename' => 'The.Sample.Show.S01E02.mp4',
            'disk_path' => 'series/the-sample-show/Season 01/The.Sample.Show.S01E02.mp4',
            'is_available' => true,
        ]);
        $otherSeriesEpisode = $otherSeries->episodes()->create([
            'season_number' => 1,
            'episode_number' => 2,
            'title' => 'Other Series Episode',
            'filename' => 'Another.Show.S01E02.mp4',
            'disk_path' => 'series/another-show/Season 01/Another.Show.S01E02.mp4',
            'is_available' => true,
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.show', $currentEpisode))
            ->assertOk()
            ->assertSee('data-next-url="'.route('episodes.show', ['episode' => $nextEpisode]).'"', false)
            ->assertSee(route('series.seasons.show', ['series' => $series, 'season' => 1]), false)
            ->assertDontSee(route('episodes.show', $otherSeriesEpisode), false);
    }

    public function test_the_player_lists_only_available_episodes_from_the_current_season(): void
    {
        $currentEpisode = $this->episodeWithFile('current', null, 5, 1, 'Current episode');
        $sameSeasonEpisode = $this->episodeWithFile('same season', null, 5, 3, 'Another Season 5 episode');
        $otherSeasonEpisode = $this->episodeWithFile('other season', null, 4, 1, 'Episode from another season');
        $unavailableEpisode = $this->episodeWithFile('unavailable', null, 5, 4, 'Unavailable episode');
        $unavailableEpisode->update(['is_available' => false]);

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.show', $currentEpisode))
            ->assertOk()
            ->assertSee('Season 05 episodes')
            ->assertSee('class="season-episode-grid"', false)
            ->assertSee('class="season-episode-card is-current"', false)
            ->assertSee('<span class="season-episode-number" aria-hidden="true">01</span>', false)
            ->assertSee('<span class="season-episode-number" aria-hidden="true">03</span>', false)
            ->assertSee('aria-current="page"', false)
            ->assertSee(route('episodes.poster', $currentEpisode), false)
            ->assertSee(route('episodes.poster', $sameSeasonEpisode), false)
            ->assertDontSee(route('episodes.poster', $otherSeasonEpisode), false)
            ->assertDontSee(route('episodes.poster', $unavailableEpisode), false)
            ->assertSee('aria-label="Season 5, Episode 1: Current episode (Currently playing)"', false)
            ->assertSee('episode-card-indicator is-current', false)
            ->assertSee('Current episode')
            ->assertSee('Another Season 5 episode')
            ->assertDontSee('Episode from another season')
            ->assertDontSee('Unavailable episode')
            ->assertSee('id="player-season-navigation-heading"', false)
            ->assertSee('class="season-grid"', false)
            ->assertSee('Browse Season 4, 1 available episodes', false)
            ->assertSee(route('seasons.show', 4), false);
    }

    public function test_season_episode_cards_render_numbers_without_requesting_posters(): void
    {
        $episode = $this->episodeWithFile('episode content', null, 5, 1, 'Episode with a private poster');

        $this->actingAs(User::factory()->create())
            ->get(route('seasons.show', 5))
            ->assertOk()
            ->assertSee('class="season-episode-grid"', false)
            ->assertSee('class="season-episode-card"', false)
            ->assertSee('<span class="season-episode-number" aria-hidden="true">01</span>', false)
            ->assertSee('aria-label="Season 5, Episode 1: Episode with a private poster"', false)
            ->assertSee('href="'.route('episodes.show', $episode).'"', false)
            ->assertDontSee(route('episodes.poster', $episode), false)
            ->assertDontSee('season-episode-poster', false)
            ->assertDontSee('season-episode-heading', false);
    }

    public function test_the_player_selects_and_lists_an_existing_original_subtitle(): void
    {
        $episode = $this->episodeWithFile('0123456789', 'friends/Season 01/Friends.S01E01.sample.srt');

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.show', $episode))
            ->assertOk()
            ->assertSee('<option value="legacy"', false)
            ->assertSee('Original (AR)')
            ->assertSee('data-subtitle-url="'.route('episodes.subtitle', $episode).'"', false)
            ->assertSee('No Subtitles')
            ->assertSee('<track kind="subtitles" src="'.route('episodes.subtitle', $episode).'" srclang="ar" label="Arabic" data-subtitle-choice="legacy" default>', false);
    }

    public function test_the_player_does_not_auto_select_an_additional_subtitle_track(): void
    {
        $episode = $this->episodeWithFile('0123456789');
        $subtitlePath = 'subtitles/episode-1-en.vtt';
        Storage::disk('local')->put($subtitlePath, "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n");
        $subtitleTrack = $episode->subtitleTracks()->create([
            'language' => 'en',
            'label' => 'English · Episode 1',
            'disk_path' => $subtitlePath,
            'provider' => 'SubDL',
            'release_name' => 'Episode 1',
            'source_key' => 'episode-1-en',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.show', $episode))
            ->assertOk()
            ->assertSee('<option value="track-'.$subtitleTrack->id.'"', false)
            ->assertSee('data-subtitle-url="'.route('episodes.subtitle-tracks.show', [$episode, $subtitleTrack]).'"', false)
            ->assertSee('<option value="off"', false)
            ->assertDontSee('<track kind="subtitles"', false);
    }

    public function test_srt_sidecars_are_served_as_webvtt_to_the_authenticated_player(): void
    {
        $subtitlePath = 'friends/Season 01/Friends.S01E01.sample.srt';
        $episode = $this->episodeWithFile('0123456789', $subtitlePath);

        $this->actingAs(User::factory()->create())
            ->get(route('episodes.subtitle', $episode))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/vtt; charset=UTF-8')
            ->assertSee('WEBVTT')
            ->assertSee('00:00:01.000 --> 00:00:02.500', false);
    }

    public function test_playback_progress_is_saved_separately_for_each_user(): void
    {
        $episode = $this->episodeWithFile('0123456789');
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();

        $this->actingAs($firstUser)
            ->postJson(route('episodes.progress', $episode), ['position' => 12, 'duration' => 60])
            ->assertOk()
            ->assertJson(['position' => 12, 'completed' => false]);

        $this->actingAs($secondUser)
            ->postJson(route('episodes.progress', $episode), ['position' => 35, 'duration' => 60])
            ->assertOk()
            ->assertJson(['position' => 35, 'completed' => false]);

        $this->assertDatabaseHas('watch_progress', [
            'user_id' => $firstUser->id,
            'episode_id' => $episode->id,
            'position_seconds' => 12,
        ]);
        $this->assertDatabaseHas('watch_progress', [
            'user_id' => $secondUser->id,
            'episode_id' => $episode->id,
            'position_seconds' => 35,
        ]);
    }

    public function test_playing_to_the_end_marks_the_episode_complete(): void
    {
        $episode = $this->episodeWithFile('0123456789');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('episodes.progress', $episode), ['position' => 55, 'duration' => 60])
            ->assertOk()
            ->assertJson(['position' => 55, 'completed' => true]);
    }

    private function episodeWithFile(
        string $contents,
        ?string $subtitlePath = null,
        int $seasonNumber = 1,
        int $episodeNumber = 1,
        string $title = 'Episode 1',
    ): Episode {
        $filename = sprintf('Friends.S%02dE%02d.sample.mp4', $seasonNumber, $episodeNumber);
        $path = sprintf('friends/Season %02d/%s', $seasonNumber, $filename);

        Storage::disk('local')->put($path, $contents);

        if ($subtitlePath !== null) {
            Storage::disk('local')->put($subtitlePath, "1\n00:00:01,000 --> 00:00:02,500\nA sample subtitle.\n");
        }

        return Series::query()->where('slug', 'friends')->firstOrFail()->episodes()->create([
            'season_number' => $seasonNumber,
            'episode_number' => $episodeNumber,
            'title' => $title,
            'filename' => basename($path),
            'disk_path' => $path,
            'subtitle_path' => $subtitlePath,
            'subtitle_language' => $subtitlePath === null ? null : 'ar',
            'is_available' => true,
        ]);
    }
}
