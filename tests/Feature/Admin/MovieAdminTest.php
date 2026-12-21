<?php

namespace Tests\Feature\Admin;

use App\Models\Movie;
use App\Models\User;
use App\Support\PrivatePosterManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MovieAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_receive_403_on_admin_movie_pages(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $movie = $this->createMovie();

        $this->actingAs($member)
            ->get(route('admin.library.movies.show', $movie))
            ->assertForbidden();
    }

    public function test_administrator_can_view_edit_and_delete_a_movie(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/private-movie.mp4', '0123456789');
        Storage::disk('local')->put('movies/private-movie.poster.webp', 'poster');
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = $this->createMovie([
            'disk_path' => 'movies/private-movie.mp4',
            'poster_path' => 'movies/private-movie.poster.webp',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.show', $movie))
            ->assertOk()
            ->assertSee($movie->title)
            ->assertSee(route('movies.stream', $movie), false)
            ->assertSee('ADMIN MOVIE VIEW');

        $this->actingAs($admin)
            ->get(route('admin.library.movies.edit', $movie))
            ->assertOk()
            ->assertSee('name="title"', false)
            ->assertSee('name="description"', false)
            ->assertSee('name="poster"', false);

        $this->actingAs($admin)
            ->patch(route('admin.library.movies.update', $movie), [
                'title' => 'Updated Movie',
                'description' => 'Updated description.',
            ])
            ->assertRedirect(route('admin.library.movies.show', $movie))
            ->assertSessionHas('status', 'Movie updated.');

        $this->assertDatabaseHas('movies', [
            'id' => $movie->id,
            'title' => 'Updated Movie',
            'description' => 'Updated description.',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.library.movies.destroy', $movie))
            ->assertRedirect(route('admin.library.index'))
            ->assertSessionHas('status', 'Movie deleted.');

        $this->assertDatabaseMissing('movies', ['id' => $movie->id]);
        Storage::disk('local')->assertMissing('movies/private-movie.mp4');
        Storage::disk('local')->assertMissing('movies/private-movie.poster.webp');
    }

    public function test_administrator_can_force_generate_a_movie_poster(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/private-movie.mp4', '0123456789');
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = $this->createMovie([
            'disk_path' => 'movies/private-movie.mp4',
        ]);

        $this->mock(PrivatePosterManager::class)
            ->shouldReceive('ensure')
            ->once()
            ->with(
                'movies/private-movie.mp4',
                [
                    'type' => 'movie',
                    'title' => 'Private Movie',
                ],
                true,
            )
            ->andReturn([
                'path' => 'movies/private-movie.poster.webp',
                'source' => 'frame',
                'error' => null,
                'warning' => null,
            ]);

        $this->actingAs($admin)
            ->post(route('admin.library.movies.poster.generate', $movie))
            ->assertRedirect(route('admin.library.movies.show', $movie))
            ->assertSessionHas('status', 'Movie poster generated successfully.');

        $this->assertDatabaseHas('movies', [
            'id' => $movie->id,
            'poster_path' => 'movies/private-movie.poster.webp',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createMovie(array $attributes = []): Movie
    {
        return Movie::query()->create([
            'title' => 'Private Movie',
            'description' => 'A private movie.',
            'filename' => 'private-movie.mp4',
            'disk_path' => 'movies/private-movie.mp4',
            'poster_path' => null,
            'file_size_bytes' => 10,
            'is_available' => true,
            ...$attributes,
        ]);
    }
}
