<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\MovieWatchProgress;
use App\Models\Series;
use App\Models\User;
use App\Models\WatchProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WatchHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_watch_history_shows_only_the_current_users_latest_twelve_items(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $series = Series::query()->where('slug', 'friends')->firstOrFail();

        for ($index = 1; $index <= 13; $index++) {
            $episode = Episode::query()->create([
                'series_id' => $series->id,
                'season_number' => 1,
                'episode_number' => $index,
                'title' => 'Episode '.$index,
                'filename' => 'episode-'.$index.'.mp4',
                'disk_path' => 'series/friends/episode-'.$index.'.mp4',
                'is_available' => true,
            ]);
            WatchProgress::query()->create([
                'user_id' => $user->id,
                'episode_id' => $episode->id,
                'position_seconds' => $index * 10,
                'duration_seconds' => 1000,
            ]);
            WatchProgress::query()->where('user_id', $user->id)
                ->where('episode_id', $episode->id)
                ->update(['updated_at' => now()->subMinutes(14 - $index)]);
        }

        $otherEpisode = Episode::query()->create([
            'series_id' => $series->id,
            'season_number' => 2,
            'episode_number' => 1,
            'title' => 'Other user episode',
            'filename' => 'other.mp4',
            'disk_path' => 'series/friends/other.mp4',
            'is_available' => true,
        ]);
        WatchProgress::query()->create([
            'user_id' => $other->id,
            'episode_id' => $otherEpisode->id,
            'position_seconds' => 500,
            'duration_seconds' => 1000,
        ]);

        $response = $this->actingAs($user)
            ->get(route('watch-history.index'))
            ->assertOk()
            ->assertSee('Watch history')
            ->assertSee('Episode 13')
            ->assertDontSee('Other user episode');

        $this->assertSame(12, substr_count($response->getContent(), 'class="watch-history-row"'));
    }

    public function test_watch_history_combines_movies_and_episodes(): void
    {
        $user = User::factory()->create();
        $movie = Movie::query()->create([
            'title' => 'The Dark Knight',
            'filename' => 'dark-knight.mp4',
            'disk_path' => 'movies/dark-knight.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);
        MovieWatchProgress::query()->create([
            'user_id' => $user->id,
            'movie_id' => $movie->id,
            'position_seconds' => 500,
            'duration_seconds' => 1000,
        ]);

        $this->actingAs($user)
            ->get(route('watch-history.index'))
            ->assertOk()
            ->assertSee('The Dark Knight')
            ->assertSee('MOVIE');
    }
}
