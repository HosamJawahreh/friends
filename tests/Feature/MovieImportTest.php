<?php

namespace Tests\Feature;

use App\Jobs\ImportMovie;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\MovieSourceBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MovieImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_topcinema_and_shoof_aflam_are_registered_for_search(): void
    {
        $this->assertSame(['TopCinema', 'Shoof Aflam'], config('movie_imports.providers'));
    }

    public function test_search_displays_metadata_without_an_import_action(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker (2019)', 'TopCinema,Shoof Aflam')->andReturn([
            'results' => [[
                'site' => 'TopCinema', 'post_id' => 114379, 'title' => 'Joker (2019)',
                'url' => 'https://web6.topcinema.fan/joker-2019/',
                'poster' => 'https://web6.topcinema.fan/joker-poster.jpg',
                'description' => 'Arthur Fleck becomes Joker.', 'year' => '2019',
                'director' => ['Todd Phillips'], 'cast' => ['Joaquin Phoenix'],
                'genres' => ['Crime', 'Drama'], 'available' => false,
            ], [
                'site' => 'Shoof Aflam', 'title' => 'Joker (2019)',
                'url' => 'https://shoofaflam.tv/embed/joker-2019/',
                'poster' => '', 'description' => '', 'year' => '2019',
                'genres' => ['Drama'], 'available' => false,
            ]],
            'providers' => [
                ['name' => 'TopCinema', 'status' => 'SUCCESS'],
                ['name' => 'Shoof Aflam', 'status' => 'SUCCESS'],
            ],
        ]);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Joker (2019)']))
            ->assertOk()
            ->assertSee('Joker (2019)')
            ->assertSee('Todd Phillips')
            ->assertSee('Joaquin Phoenix')
            ->assertSee('Metadata available')
            ->assertSee('Video availability unverified')
            ->assertSee('Select movie')
            ->assertDontSee('Download to library');
    }

    public function test_metadata_preview_cannot_be_queued_for_download(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $token = Crypt::encryptString(json_encode([
            'title' => 'Joker (2019)',
            'sources' => ['TopCinema' => 'https://web6.topcinema.fan/joker/'],
            'download_variants' => [['quality' => '1080p', 'label' => '2.3 GB', 'url' => 'https://evil.example/joker.mp4']],
        ], JSON_THROW_ON_ERROR));
        $this->actingAs($admin)->from(route('admin.library.movies.create'))
            ->post(route('admin.library.movies.import'), [
                'candidate' => $token, 'variant' => 0,
            ])
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHasErrors('variant');
        $this->assertDatabaseCount('movie_imports', 0);
    }

    public function test_selected_movie_can_queue_an_approved_direct_video_and_preserve_merged_metadata(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        config(['movie_imports.authorized_media_hosts' => ['cdn-video.xyz']]);
        Queue::fake([ImportMovie::class]);
        $token = Crypt::encryptString(json_encode([
            'title' => 'Joker (2019)', 'description' => 'Arthur Fleck story.',
            'poster' => 'https://web6.topcinema.fan/joker.jpg',
            'year' => '2019', 'director' => ['Todd Phillips'],
            'sources' => [
                'TopCinema' => 'https://web6.topcinema.fan/joker/',
                'Shoof Aflam' => 'https://shoofaflam.tv/embed/joker/',
            ],
            'download_variants' => [[
                'quality' => '1080p', 'label' => '2.3 GB',
                'url' => 'https://serv-stream.cdn-video.xyz/joker.mp4?token=short',
            ]],
        ], JSON_THROW_ON_ERROR));
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('resolve', 'https://web6.topcinema.fan/joker/')
            ->andReturn(['variants' => [
                ['quality' => '1080p', 'label' => '2.3 GB', 'url' => 'https://serv-stream.cdn-video.xyz/joker.mp4?token=short'],
            ]]);

        $this->actingAs($admin)->post(route('admin.library.movies.source-select'), ['candidate' => $token])
            ->assertOk()->assertSee('Joker (2019)')->assertSee('Download and verify movie');
        $this->actingAs($admin)->post(route('admin.library.movies.import'), [
            'candidate' => $token, 'variant' => 0,
        ])->assertRedirect(route('admin.library.movies.create'));

        $this->assertDatabaseHas('movie_imports', ['title' => 'Joker (2019)', 'source' => 'TopCinema', 'status' => 'queued']);
        $this->assertSame(['Todd Phillips'], MovieImport::query()->firstOrFail()->source_metadata['director']);
        Queue::assertPushed(ImportMovie::class, 1);
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_search_keeps_existing_local_movie_visible(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = Movie::query()->create([
            'title' => 'Joker (2019)', 'filename' => 'joker.mp4',
            'disk_path' => 'movies/joker.mp4', 'file_size_bytes' => 10,
            'is_available' => true,
        ]);
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker', 'TopCinema,Shoof Aflam')
            ->andReturn(['results' => [], 'providers' => [
                ['name' => 'TopCinema', 'status' => 'NO_RESULTS'],
                ['name' => 'Shoof Aflam', 'status' => 'NO_RESULTS'],
            ]]);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()->assertSee('YOUR LIBRARY')->assertSee(route('admin.library.movies.show', $movie));
    }

    public function test_provider_failures_are_included_in_search_diagnostics(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Log::spy();
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker 2019', 'TopCinema,Shoof Aflam')->andReturn([
            'results' => [],
            'providers' => [
                ['name' => 'TopCinema', 'status' => 'PROVIDER_ERROR', 'message' => 'Provider API returned HTTP 503.'],
                ['name' => 'Shoof Aflam', 'status' => 'PROVIDER_ERROR', 'message' => 'Provider API redirected.'],
            ],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker 2019']))
            ->assertOk()
            ->assertSee('TopCinema: Provider API returned HTTP 503.', false)
            ->assertSee('Shoof Aflam: Provider API redirected.', false);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Movie metadata providers were unavailable.'
                && count($context['provider_errors'] ?? []) === 2
                && is_string($context['diagnostic_id'] ?? null));
    }

    public function test_search_explains_when_the_required_oracle_tunnel_is_missing(): void
    {
        config(['movie_imports.cdp_url' => null]);
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker 2019']))
            ->assertOk()
            ->assertSee('not connected to the Oracle browser service')
            ->assertSee('MOVIE_SOURCE_CDP_URL');
    }
}
