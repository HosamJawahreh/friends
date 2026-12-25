<?php

namespace Tests\Feature\Admin;

use App\Models\Movie;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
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
            ->assertSee('name="poster"', false)
            ->assertSee(route('admin.library.movies.refresh-metadata', $movie), false);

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

    public function test_administrator_can_refresh_a_movies_official_description_and_poster(): void
    {
        Storage::fake('local');
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response(
                $this->catalogEvent().$this->catalogDone(),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
            'www.filmohub.com/api/img*' => Http::response(
                File::get(public_path('images/hero/central-perk-cafe.webp')),
                200,
                ['Content-Type' => 'image/webp'],
            ),
        ]);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = $this->createMovie([
            'title' => 'Scent of a Woman (1992)',
            'description' => 'Promotional streaming copy.',
            'disk_path' => 'movies/scent-of-a-woman.mp4',
            'source_metadata' => ['year' => 1992],
        ]);

        $this->actingAs($admin)
            ->post(route('admin.library.movies.refresh-metadata', $movie))
            ->assertRedirect(route('admin.library.movies.edit', $movie))
            ->assertSessionHas('status', 'Official movie metadata and poster refreshed.');

        $this->assertDatabaseHas('movies', [
            'id' => $movie->id,
            'description' => 'Official catalog overview.',
            'poster_path' => 'movies/scent-of-a-woman.poster.webp',
        ]);
        $this->assertSame('TMDb', $movie->fresh()->source_metadata['metadata_field_sources']['description']);
        Storage::disk('local')->assertExists('movies/scent-of-a-woman.poster.webp');
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.filmohub.com/api/img?p=scent');
    }

    public function test_members_cannot_refresh_movie_metadata(): void
    {
        Http::preventStrayRequests();
        $movie = $this->createMovie();

        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->post(route('admin.library.movies.refresh-metadata', $movie))
            ->assertForbidden();

        $this->assertSame('A private movie.', $movie->fresh()->description);
    }

    private function catalogEvent(): string
    {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode([
                'title' => [
                    'title' => 'Scent of a Woman',
                    'mediaType' => 'movie',
                    'releaseYear' => 1992,
                    'tmdbId' => 9475,
                    'overview' => 'Official catalog overview.',
                    'posterUrl' => '/api/img?p=scent',
                ],
                'source' => 'catalog',
            ], JSON_THROW_ON_ERROR).PHP_EOL.PHP_EOL;
    }

    private function catalogDone(): string
    {
        return 'event: done'.PHP_EOL.'data: {"total":1}'.PHP_EOL.PHP_EOL;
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
