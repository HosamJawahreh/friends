<?php

namespace Tests\Feature\Admin;

use App\Models\Movie;
use App\Models\User;
use App\Support\EpisodePosterGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class MovieUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_upload_page_redirects_to_login(): void
    {
        $this->get(route('admin.movies.index'))
            ->assertRedirect(route('login'));
    }

    public function test_members_receive_403_when_opening_the_movie_upload_manager(): void
    {
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->get(route('admin.movies.index'))
            ->assertForbidden();
    }

    public function test_members_receive_403_when_uploading_a_movie(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->post(route('admin.movies.store'), [
                'movie' => UploadedFile::fake()->create('The.Matrix.1999.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_administrators_can_open_the_upload_manager_without_entering_movie_details(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.movies.index'))
            ->assertOk()
            ->assertSee('Titles and cover art are created automatically')
            ->assertSee('accept=".mp4,video/mp4"', false)
            ->assertDontSee('name="title"', false);
    }

    public function test_administrators_can_upload_movies_with_filename_derived_titles_and_generated_covers(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn('/fake/ffmpeg');
        $this->mock(EpisodePosterGenerator::class)
            ->shouldReceive('generate')
            ->once()
            ->andReturnUsing(static function (string $binary, string $videoPath, string $posterPath): ?string {
                if ($binary !== '/fake/ffmpeg' || ! is_file($videoPath)) {
                    return 'The upload was not available to the cover generator.';
                }

                file_put_contents($posterPath, 'generated cover');

                return null;
            });

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'movie' => UploadedFile::fake()
                    ->create('The.Matrix.1999.1080p.WEB-DL.mp4', 1, 'video/mp4')
                    ->size(500_000),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('movie.title', 'The Matrix 1999')
            ->assertJsonPath('poster_ready', true)
            ->assertJsonPath('warning', null);

        $movie = Movie::query()->sole();
        $this->assertModelExists($movie);
        $this->assertSame('The Matrix 1999', $movie->title);
        $this->assertSame('The.Matrix.1999.1080p.WEB-DL.mp4', $movie->filename);
        Storage::disk('local')->assertExists([
            $movie->disk_path,
            $movie->poster_path,
        ]);
    }

    public function test_movies_are_still_uploaded_when_ffmpeg_is_unavailable(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn(null);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'movie' => UploadedFile::fake()->create('The.Matrix.1999.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('movie.title', 'The Matrix 1999')
            ->assertJsonPath('poster_ready', false)
            ->assertJsonPath('warning', 'The movie was uploaded, but its cover could not be generated. Check FFmpeg availability.');

        $movie = Movie::query()->sole();
        $this->assertNull($movie->poster_path);
        Storage::disk('local')->assertExists($movie->disk_path);
    }

    public function test_uploads_reject_non_mp4_content_with_a_clear_validation_error(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'movie' => UploadedFile::fake()->create('The.Matrix.mp4', 1, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'movie' => 'Only valid MP4 video content can be uploaded.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_uploads_reject_non_mp4_filenames_even_when_the_content_is_video(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'movie' => UploadedFile::fake()->create('The.Matrix.mov', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'movie' => 'Movie filenames must use the .mp4 extension.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_uploads_reject_movies_larger_than_two_gigabytes(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'movie' => UploadedFile::fake()
                    ->create('The.Matrix.mp4', 1, 'video/mp4')
                    ->size(2_097_153),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'movie' => 'Each movie must be 2 GB or smaller.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }
}
