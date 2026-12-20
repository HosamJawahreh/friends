<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_authenticated_user_sees_friends_seasons_and_empty_library_sections_without_fake_entries(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Choose a season')
            ->assertSee('Search the library')
            ->assertSee('Your movie night starts here.')
            ->assertSee('Browse Friends by season.')
            ->assertSee('Season 10')
            ->assertSee('images/hero/central-perk-cafe.webp')
            ->assertDontSee('images/hero/friends-fountain.webp');

        foreach (range(1, 10) as $season) {
            $response->assertSee('images/seasons/season-'.str_pad((string) $season, 2, '0', STR_PAD_LEFT).'.jpg');
        }
    }

    public function test_home_shows_available_movies_and_friends_seasons_without_listing_all_episodes(): void
    {
        $episode = $this->createEpisode('The Pilot', 1, 1);
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');
        $unavailableMovie = $this->createMovie('Unavailable Film', 'Unavailable.Film.mp4', false);

        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Choose a season')
            ->assertSee($movie->title)
            ->assertSee(route('movies.show', $movie))
            ->assertDontSee($episode->title)
            ->assertDontSee($unavailableMovie->title);
    }

    public function test_home_search_groups_matching_movies_and_friends_episodes(): void
    {
        $matchingEpisode = $this->createEpisode('The Holiday Special', 1, 1);
        $otherEpisode = $this->createEpisode('The Pilot', 1, 2);
        $matchingMovie = $this->createMovie(
            'Family Evening',
            'Family.Evening.mp4',
            true,
            'A holiday adventure for the whole family.',
        );
        $otherMovie = $this->createMovie('Quiet Night', 'Quiet.Night.mp4', true, 'A calm evening at home.');

        $this->actingAs(User::factory()->create())
            ->get(route('home', ['q' => 'Holiday']))
            ->assertOk()
            ->assertSee('Movies')
            ->assertSee('Episodes')
            ->assertSee($matchingMovie->title)
            ->assertSee($matchingEpisode->title)
            ->assertDontSee($otherMovie->title)
            ->assertDontSee($otherEpisode->title);
    }

    public function test_continue_watching_prefers_the_newest_movie_progress_over_an_older_episode(): void
    {
        $this->travelTo('2026-12-20 12:00:00');
        $user = User::factory()->create();
        $episode = $this->createEpisode('An Older Episode', 1, 1);
        $movie = $this->createMovie('The Newest Movie', 'The.Newest.Movie.mp4');

        $user->watchProgress()->create([
            'episode_id' => $episode->id,
            'position_seconds' => 20,
            'duration_seconds' => 100,
        ]);
        $this->travel(1)->seconds();
        $user->movieWatchProgress()->create([
            'movie_id' => $movie->id,
            'position_seconds' => 40,
            'duration_seconds' => 120,
        ]);

        $response = $this->actingAs($user)->get(route('home'))->assertOk();

        $response->assertSee(route('movies.show', $movie), false)
            ->assertDontSee(route('episodes.show', $episode), false);
        self::assertSame(1, substr_count((string) $response->getContent(), 'episode-card continue-card'));
    }

    public function test_continue_watching_prefers_the_newest_episode_progress_over_an_older_movie(): void
    {
        $this->travelTo('2026-12-20 12:00:00');
        $user = User::factory()->create();
        $movie = $this->createMovie('An Older Movie', 'An.Older.Movie.mp4');
        $episode = $this->createEpisode('The Newest Episode', 1, 1);

        $user->movieWatchProgress()->create([
            'movie_id' => $movie->id,
            'position_seconds' => 40,
            'duration_seconds' => 120,
        ]);
        $this->travel(1)->seconds();
        $user->watchProgress()->create([
            'episode_id' => $episode->id,
            'position_seconds' => 20,
            'duration_seconds' => 100,
        ]);

        $response = $this->actingAs($user)->get(route('home'))->assertOk();

        $response->assertSee(route('episodes.show', $episode), false);
        self::assertSame(1, substr_count((string) $response->getContent(), 'episode-card continue-card'));
    }

    public function test_continue_watching_ignores_completed_and_unavailable_progress(): void
    {
        $this->travelTo('2026-12-20 12:00:00');
        $user = User::factory()->create();
        $availableEpisode = $this->createEpisode('Available Episode', 1, 1);
        $completedMovie = $this->createMovie('Completed Movie', 'Completed.Movie.mp4');
        $unavailableEpisode = $this->createEpisode('Unavailable Episode', 1, 2);
        $unavailableEpisode->update(['is_available' => false]);

        $user->watchProgress()->create([
            'episode_id' => $availableEpisode->id,
            'position_seconds' => 20,
            'duration_seconds' => 100,
        ]);
        $this->travel(1)->seconds();
        $user->movieWatchProgress()->create([
            'movie_id' => $completedMovie->id,
            'position_seconds' => 120,
            'duration_seconds' => 120,
            'completed_at' => now(),
        ]);
        $this->travel(1)->seconds();
        $user->watchProgress()->create([
            'episode_id' => $unavailableEpisode->id,
            'position_seconds' => 30,
            'duration_seconds' => 100,
        ]);

        $response = $this->actingAs($user)->get(route('home'))->assertOk();
        $content = (string) $response->getContent();

        $response->assertSee(route('episodes.show', $availableEpisode), false)
            ->assertDontSee(route('episodes.show', $unavailableEpisode), false);
        self::assertSame(1, substr_count($content, 'episode-card continue-card'));
        self::assertSame(1, substr_count($content, 'href="'.route('movies.show', $completedMovie).'"'));
    }

    public function test_an_authenticated_user_can_browse_each_empty_season_without_fake_episodes(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->get(route('seasons.show', 5))
            ->assertOk()
            ->assertSee('Season 05')
            ->assertSee('images/hero/central-perk-cafe.webp')
            ->assertSee('images/seasons/season-05.jpg')
            ->assertSee('Switch seasons')
            ->assertSee('class="season-grid"', false)
            ->assertDontSee('images/hero/friends-fountain.webp')
            ->assertSee('This season is waiting for its episodes.');

        foreach (range(1, 10) as $season) {
            $response->assertSee(route('seasons.show', $season), false);
        }

        $this->get('/seasons/11')->assertNotFound();
    }

    private function createEpisode(string $title, int $seasonNumber, int $episodeNumber): Episode
    {
        return Episode::query()->create([
            'season_number' => $seasonNumber,
            'episode_number' => $episodeNumber,
            'title' => $title,
            'filename' => sprintf('Friends.S%02dE%02d.mp4', $seasonNumber, $episodeNumber),
            'disk_path' => sprintf('friends/Season %02d/Friends.S%02dE%02d.mp4', $seasonNumber, $seasonNumber, $episodeNumber),
            'is_available' => true,
        ]);
    }

    private function createMovie(
        string $title,
        string $filename,
        bool $isAvailable = true,
        ?string $description = null,
    ): Movie {
        return Movie::query()->create([
            'title' => $title,
            'description' => $description,
            'filename' => $filename,
            'disk_path' => 'movies/'.$filename,
            'file_size_bytes' => 10,
            'is_available' => $isAvailable,
        ]);
    }
}
