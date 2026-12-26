<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\Series;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FavoritesTest extends TestCase
{
    use RefreshDatabase;

    public function test_favorites_page_requires_an_authenticated_session(): void
    {
        $this->get(route('favorites.index'))
            ->assertRedirect(route('login'));
    }

    public function test_users_can_add_and_remove_movies_and_series_from_favorites(): void
    {
        $user = User::factory()->create();
        $movie = $this->createMovie('A Favorite Movie');
        $series = Series::factory()->create();

        $this->actingAs($user)
            ->putJson(route('movies.favorites.store', $movie))
            ->assertOk()
            ->assertJson(['favorited' => true]);

        $this->assertDatabaseHas('movie_favorites', [
            'user_id' => $user->id,
            'movie_id' => $movie->id,
        ]);

        $this->putJson(route('movies.favorites.store', $movie))
            ->assertOk();
        $this->assertDatabaseCount('movie_favorites', 1);

        $this->putJson(route('series.favorites.store', $series))
            ->assertOk()
            ->assertJson(['favorited' => true]);
        $this->assertDatabaseHas('series_favorites', [
            'user_id' => $user->id,
            'series_id' => $series->id,
        ]);

        $this->deleteJson(route('movies.favorites.destroy', $movie))
            ->assertOk()
            ->assertJson(['favorited' => false]);
        $this->deleteJson(route('series.favorites.destroy', $series))
            ->assertOk()
            ->assertJson(['favorited' => false]);

        $this->assertDatabaseMissing('movie_favorites', [
            'user_id' => $user->id,
            'movie_id' => $movie->id,
        ]);
        $this->assertDatabaseMissing('series_favorites', [
            'user_id' => $user->id,
            'series_id' => $series->id,
        ]);
    }

    public function test_favorites_and_media_pages_show_the_current_users_saved_items(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $movie = $this->createMovie('My Favorite Movie');
        $series = Series::factory()->create([
            'title' => 'My Favorite Series',
            'slug' => 'my-favorite-series',
        ]);
        $otherMovie = $this->createMovie('Another User Movie');
        $user->favoriteMovies()->attach($movie);
        $user->favoriteSeries()->attach($series);
        $otherUser->favoriteMovies()->attach($otherMovie);

        $this->actingAs($user)
            ->get(route('favorites.index'))
            ->assertOk()
            ->assertSee('My Favorite Movie')
            ->assertSee('My Favorite Series')
            ->assertDontSee('Another User Movie');

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('aria-label="Remove from favorites"', false)
            ->assertSee('aria-pressed="true"', false)
            ->assertSee('My Favorite Movie')
            ->assertSee('My Favorite Series');

        $this->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('aria-label="Remove from favorites"', false)
            ->assertSee('aria-pressed="true"', false);

        $this->get(route('series.show', $series))
            ->assertOk()
            ->assertSee('title="Remove from favorites"', false)
            ->assertSee('aria-pressed="true"', false);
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
