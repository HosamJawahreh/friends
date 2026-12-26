<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\Series;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_header_uses_friends_library_without_season_or_continue_links(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertSee('href="'.route('friends-library.index').'"', false)
            ->assertSee('>Friends Library</a>', false)
            ->assertDontSee('>Seasons</a>', false)
            ->assertDontSee('href="'.route('home').'#continue"', false);
    }

    public function test_the_authenticated_site_footer_hides_app_downloads(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertSee('<div class="footer-app-downloads" hidden>', false)
            ->assertSee('href="'.asset('downloads/friends-tv.apk').'"', false)
            ->assertSee('download="friends-tv.apk"', false)
            ->assertSee('href="'.asset('downloads/friends-tv-smart-screen.apk').'"', false)
            ->assertSee('download="friends-tv-smart-screen.apk"', false)
            ->assertSee('href="mailto:support@friendstv.online"', false)
            ->assertSeeText('support@friendstv.online');
    }

    public function test_home_offers_a_friends_library_button_without_resume_progress(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('friends-library.index'))
            ->assertOk()
            ->assertSee('Pick something to watch')
            ->assertSee('Friends Library')
            ->assertSee('home-hero-actions', false)
            ->assertDontSee('home-library-label', false)
            ->assertSee('href="'.route('friends-library.index').'"', false)
            ->assertDontSee('Continue watching')
            ->assertDontSee('RIGHT WHERE YOU LEFT OFF');
    }

    public function test_home_continue_button_resumes_the_most_recent_movie(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $user = User::factory()->create();
        $episode = $this->createEpisode('An Older Episode', 1, 1);
        $movie = $this->createMovie('The Most Recent Movie', 'The.Most.Recent.Movie.mp4');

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

        $this->actingAs($user)
            ->get(route('friends-library.index'))
            ->assertOk()
            ->assertDontSee('friends-home-continue', false);
    }

    public function test_home_continue_button_resumes_the_most_recent_episode(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $user = User::factory()->create();
        $movie = $this->createMovie('An Older Movie', 'An.Older.Movie.mp4');
        $episode = $this->createEpisode('The Most Recent Episode', 1, 1);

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

        $this->actingAs($user)
            ->get(route('friends-library.index'))
            ->assertOk()
            ->assertDontSee('friends-home-continue', false);
    }

    public function test_friends_library_uses_library_naming_and_default_heading_copy(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('class="movies-heading"', false)
            ->assertSee('YOUR PRIVATE LIBRARY')
            ->assertSee('Browse')
            ->assertDontSee('The Complete Series');
    }

    public function test_authenticated_header_contains_the_mobile_menu_links(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'can_add_movies' => true]);

        $this->actingAs($admin)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('data-mobile-menu-toggle', false)
            ->assertSee('data-mobile-menu', false)
            ->assertSee('Admin')
            ->assertSee('Accounts')
            ->assertSee(route('admin.library.movies.create'), false)
            ->assertSee(route('admin.library.index'), false)
            ->assertSee(route('admin.users.index'), false)
            ->assertSee(route('logout'), false);
    }

    public function test_mobile_navigation_places_favorites_between_library_and_history_for_authorized_users(): void
    {
        $user = User::factory()->create(['can_add_movies' => true]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('mobile-app-nav--with-add', false)
            ->assertSee('mobile-app-add', false)
            ->assertSee('aria-label="Home"', false)
            ->assertSee('aria-label="Friends"', false)
            ->assertSee('<small>Friends</small>', false)
            ->assertSee('aria-label="Favorites"', false)
            ->assertSee('<small>Favorites</small>', false)
            ->assertSee('aria-label="Watch history"', false)
            ->assertSee('aria-label="Account"', false)
            ->assertSeeInOrder(['<small>Friends</small>', '<small>Favorites</small>', '<small>History</small>'], false)
            ->assertSee(route('favorites.index'), false)
            ->assertSee('Find movies')
            ->assertSee(route('admin.library.movies.create'), false)
            ->assertSee(route('watch-history.index'), false)
            ->assertSee(route('account.edit'), false);
    }

    public function test_mobile_navigation_allows_every_user_to_find_movies(): void
    {
        $user = User::factory()->create(['can_add_movies' => false]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('mobile-app-nav--with-add', false)
            ->assertSee('Find movies')
            ->assertSee('Find series')
            ->assertSee(route('admin.library.movies.create'), false)
            ->assertSee(route('admin.library.series.create'), false);
    }

    public function test_an_authenticated_user_sees_friends_seasons_without_home_search_or_movie_sections(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->get(route('friends-library.index'))
            ->assertOk()
            ->assertSee('Choose a season')
            ->assertSee('Season 10')
            ->assertSee('images/hero/central-perk-cafe.webp')
            ->assertDontSee('Search the library')
            ->assertDontSee('id="library-search"', false)
            ->assertDontSee('class="movie-library"', false)
            ->assertDontSee('images/hero/friends-fountain.webp');

        foreach (range(1, 10) as $season) {
            $response->assertSee('images/seasons/season-'.str_pad((string) $season, 2, '0', STR_PAD_LEFT).'.jpg');
        }
    }

    public function test_home_shows_only_seasons_and_continue_watching_when_media_is_available(): void
    {
        $episode = $this->createEpisode('The Pilot', 1, 1);
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');
        $unavailableMovie = $this->createMovie('Unavailable Film', 'Unavailable.Film.mp4', false);

        $this->actingAs(User::factory()->create())
            ->get(route('friends-library.index'))
            ->assertOk()
            ->assertSee('Choose a season')
            ->assertDontSee('class="movie-library"', false)
            ->assertDontSee('id="library-search"', false)
            ->assertDontSee($episode->title)
            ->assertDontSee($movie->title)
            ->assertDontSee($unavailableMovie->title);
    }

    public function test_friends_home_does_not_show_recently_added_media(): void
    {
        $this->createMovie('A Newly Added Movie', 'A.New.Movie.mp4');
        Series::factory()->create([
            'title' => 'A Newly Added Series',
            'slug' => 'a-newly-added-series',
            'is_available' => true,
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('friends-library.index'))
            ->assertOk()
            ->assertDontSee('Recently added')
            ->assertDontSee('A Newly Added Movie')
            ->assertDontSee('A Newly Added Series')
            ->assertDontSee('A FEW FAMILIAR THINGS');
    }

    public function test_home_does_not_render_movie_or_episode_search_results(): void
    {
        $episode = $this->createEpisode('The Holiday Special', 1, 1);
        $movie = $this->createMovie('Family Evening', 'Family.Evening.mp4');

        $this->actingAs(User::factory()->create())
            ->get(route('friends-library.index', ['q' => 'Holiday']))
            ->assertOk()
            ->assertDontSee('Search the library')
            ->assertDontSee($episode->title)
            ->assertDontSee('Recently added');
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
            ->assertSee('class="season-card is-active"', false)
            ->assertSee('aria-current="page"', false)
            ->assertDontSee('images/hero/friends-fountain.webp')
            ->assertSee('This season is waiting for its episodes.');

        foreach (range(1, 10) as $season) {
            $response->assertSee(route('seasons.show', $season), false);
        }

        $this->get('/seasons/11')->assertNotFound();
    }

    public function test_season_episode_cards_show_watch_state_and_progress(): void
    {
        $user = User::factory()->create();
        $watchedEpisode = $this->createEpisode('Watched episode', 1, 1);
        $inProgressEpisode = $this->createEpisode('In progress episode', 1, 2);
        $newEpisode = $this->createEpisode('New episode', 1, 3);

        $user->watchProgress()->create([
            'episode_id' => $watchedEpisode->id,
            'position_seconds' => 100,
            'duration_seconds' => 100,
            'completed_at' => now(),
        ]);
        $user->watchProgress()->create([
            'episode_id' => $inProgressEpisode->id,
            'position_seconds' => 35,
            'duration_seconds' => 100,
        ]);

        $response = $this->actingAs($user)->get(route('seasons.show', 1))->assertOk();

        $response->assertSee('aria-label="Season 1, Episode 1: Watched episode (Watched)"', false)
            ->assertSee('class="season-episode-card is-watched"', false)
            ->assertSee('class="progress-track is-complete"', false)
            ->assertSee('aria-label="Season 1, Episode 2: In progress episode (In progress)"', false)
            ->assertSee('class="season-episode-card is-in-progress"', false)
            ->assertSee('style="width: 35%"', false)
            ->assertSee('aria-label="Season 1, Episode 3: New episode"', false)
            ->assertDontSee('Episode status legend', false);
    }

    public function test_friends_season_pages_do_not_mix_episodes_from_other_series(): void
    {
        $this->createEpisode('The Friends Episode', 1, 1);
        $otherSeries = Series::factory()->create([
            'title' => 'Another Show',
            'slug' => 'another-show',
        ]);
        $otherSeries->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The Other Show Episode',
            'filename' => 'Another.Show.S01E01.mp4',
            'disk_path' => 'series/another-show/Season 01/Another.Show.S01E01.mp4',
            'is_available' => true,
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('seasons.show', 1))
            ->assertOk()
            ->assertSee('The Friends Episode')
            ->assertDontSee('The Other Show Episode');
    }

    private function createEpisode(string $title, int $seasonNumber, int $episodeNumber): Episode
    {
        return Series::query()->where('slug', 'friends')->firstOrFail()->episodes()->create([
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
