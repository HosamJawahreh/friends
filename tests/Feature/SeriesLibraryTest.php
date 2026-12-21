<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\Series;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SeriesLibraryTest extends TestCase
{
    use RefreshDatabase;

    public function test_series_pages_require_an_authenticated_session(): void
    {
        $series = Series::factory()->create();

        $this->get(route('series.show', $series))
            ->assertRedirect(route('login'));
    }

    public function test_friends_tv_filters_the_mixed_library_by_media_type(): void
    {
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
        ]);
        $movie = Movie::query()->create([
            'title' => 'A Sample Movie',
            'description' => 'A film for the private library.',
            'filename' => 'A.Sample.Movie.mp4',
            'disk_path' => 'movies/A.Sample.Movie.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('movies.index', ['type' => 'all']))
            ->assertOk()
            ->assertSee($series->title)
            ->assertSee($movie->title)
            ->assertSee(route('series.show', $series), false)
            ->assertSee(route('movies.show', $movie), false);

        $this->get(route('movies.index', ['type' => 'movies']))
            ->assertOk()
            ->assertSee($movie->title)
            ->assertDontSee($series->title);

        $this->get(route('movies.index', ['type' => 'series']))
            ->assertOk()
            ->assertSee($series->title)
            ->assertDontSee($movie->title);
    }

    public function test_series_season_pages_only_list_episodes_from_that_series(): void
    {
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
        ]);
        $otherSeries = Series::factory()->create([
            'title' => 'Another Show',
            'slug' => 'another-show',
        ]);
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The Premiere',
            'filename' => 'The.Sample.Show.S01E01.The.Premiere.mp4',
            'disk_path' => 'series/the-sample-show/Season 01/The.Sample.Show.S01E01.The.Premiere.mp4',
            'is_available' => true,
        ]);
        $otherSeries->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'A Different Premiere',
            'filename' => 'Another.Show.S01E01.mp4',
            'disk_path' => 'series/another-show/Season 01/Another.Show.S01E01.mp4',
            'is_available' => true,
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('series.show', $series))
            ->assertOk()
            ->assertSee($series->title)
            ->assertSee(route('series.seasons.show', ['series' => $series, 'season' => 1]), false);

        $this->get(route('series.seasons.show', ['series' => $series, 'season' => 1]))
            ->assertOk()
            ->assertSee($episode->title)
            ->assertSee(route('episodes.show', $episode), false)
            ->assertDontSee('A Different Premiere');

        $this->get(route('series.seasons.show', ['series' => $series, 'season' => 2]))
            ->assertNotFound();
    }

    public function test_series_progress_is_private_to_each_users_library_cards(): void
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
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();
        $firstUser->watchProgress()->create([
            'episode_id' => $episode->id,
            'position_seconds' => 25,
            'duration_seconds' => 100,
        ]);

        $this->actingAs($firstUser)
            ->get(route('movies.index', ['type' => 'series']))
            ->assertOk()
            ->assertSee(route('episodes.show', $episode), false)
            ->assertSee('aria-label="Resume The Sample Show"', false);

        $this->actingAs($secondUser)
            ->get(route('movies.index', ['type' => 'series']))
            ->assertOk()
            ->assertSee(route('series.show', $series), false)
            ->assertDontSee(route('episodes.show', $episode), false);
    }

    public function test_series_descriptions_are_escaped_in_the_browser(): void
    {
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
            'description' => '<script>alert(1)</script>',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('series.show', $series))
            ->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_series_poster_uses_an_existing_first_episode_cover_when_no_series_poster_exists(): void
    {
        Storage::fake('local');
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
        ]);
        $episodePath = 'series/the-sample-show/Season 01/The.Sample.Show.S01E01.mp4';
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The Premiere',
            'filename' => basename($episodePath),
            'disk_path' => $episodePath,
            'is_available' => true,
        ]);
        $posterPath = pathinfo($episode->disk_path, PATHINFO_DIRNAME).'/The.Sample.Show.S01E01.poster.webp';
        Storage::disk('local')->put($posterPath, File::get(public_path('images/hero/central-perk-cafe.webp')));

        $this->actingAs(User::factory()->create())
            ->get(route('series.poster', $series))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_non_friends_series_poster_falls_back_to_cinematic_placeholder(): void
    {
        Storage::fake('local');
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('series.poster', $series))
            ->assertRedirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
    }

    public function test_library_filters_reject_unrecognized_media_types(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('movies.index', ['type' => "series' OR 1=1--"]))
            ->assertSessionHasErrors('type');
    }
}
