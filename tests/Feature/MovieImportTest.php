<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\User;
use App\Support\MovieSourceBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MovieImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_aflaam_is_primary_followed_by_mycima_and_topcinema(): void
    {
        $this->assertSame(['Aflaam', 'MyCima', 'TopCinema'], config('movie_imports.providers'));
    }

    public function test_search_displays_metadata_without_an_import_action(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker (2019)', 'Aflaam,MyCima,TopCinema')->andReturn([
            'results' => [[
                'site' => 'TopCinema', 'post_id' => 114379, 'title' => 'Joker (2019)',
                'url' => 'https://web6.topcinema.fan/joker-2019/',
                'poster' => 'https://web6.topcinema.fan/joker-poster.jpg',
                'description' => 'Arthur Fleck becomes Joker.', 'year' => '2019',
                'director' => ['Todd Phillips'], 'cast' => ['Joaquin Phoenix'],
                'genres' => ['Crime', 'Drama'], 'available' => false,
            ]],
            'providers' => [
                ['name' => 'MyCima', 'status' => 'NO_MATCH', 'raw_count' => 1],
                ['name' => 'TopCinema', 'status' => 'SUCCESS'],
            ],
        ]);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Joker (2019)']))
            ->assertOk()
            ->assertSee('Joker (2019)')
            ->assertSee('Todd Phillips')
            ->assertSee('Joaquin Phoenix')
            ->assertSee('Metadata available')
            ->assertSee('No matching title/year')
            ->assertSee('none matched the requested title and release year')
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

    public function test_aflaam_joker_match_is_the_primary_download_choice_and_topcinema_metadata_supplements_it(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'joker 2019', 'Aflaam,MyCima,TopCinema')->andReturn([
            'results' => [
                [
                    'site' => 'TopCinema', 'post_id' => 114379, 'title' => 'Joker (2019)',
                    'url' => 'https://web6.topcinema.fan/joker-2019/', 'poster' => 'https://web6.topcinema.fan/joker.jpg',
                    'description' => 'TopCinema synopsis.', 'year' => '2019', 'genres' => ['Crime', 'Drama'],
                    'director' => ['Todd Phillips'], 'cast' => ['Joaquin Phoenix'], 'available' => false,
                ],
                [
                    'site' => 'Aflaam', 'external_id' => '920', 'original_title' => 'Joker', 'title' => 'Joker (2019)',
                    'url' => 'https://aflaam.com/movie/920/joker', 'poster' => 'https://images.aflaam.com/joker.jpg',
                    'description' => 'Aflaam synopsis.', 'year' => '2019', 'genres' => ['Crime'],
                    'available' => false,
                ],
            ],
            'providers' => [
                ['name' => 'Aflaam', 'status' => 'MATCH_FOUND'],
                ['name' => 'MyCima', 'status' => 'NO_MATCH', 'raw_count' => 2],
                ['name' => 'TopCinema', 'status' => 'SUCCESS'],
            ],
        ]);
        $search = $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'joker 2019']))
            ->assertOk()->assertSee('Aflaam PRIORITY')->assertSee('Metadata from Aflaam + TopCinema')
            ->assertSee('Download resolution starts with Aflaam');
        $result = $search->viewData('results')[0];
        $this->assertSame('Aflaam', $result['site']);
        $this->assertSame('Aflaam', $result['download_provider']);
        $this->assertSame(['Aflaam', 'TopCinema'], array_keys($result['sources']));
        $this->assertSame(['Todd Phillips'], $result['director']);
        $this->assertSame(['TopCinema'], $result['metadata_provenance']['director']);

        $browser->shouldReceive('run')->once()->with('resolve', 'https://aflaam.com/movie/920/joker', 'Aflaam')
            ->andReturn(['variants' => [
                ['quality' => '720p', 'label' => '822 MB', 'server' => 'af2.dl365s.com', 'url' => 'https://af2.dl365s.com/joker.mp4?temporary=preview'],
            ]]);
        $selected = $this->actingAs($admin)->post(route('admin.library.movies.source-select'), [
            'candidate' => $result['token'],
        ])->assertOk()->assertSee('Metadata from Aflaam and TopCinema')
            ->assertSee('Download preview resolved through Aflaam')
            ->assertSee('fresh URL will be resolved when you import');
        $selectedMovie = $selected->viewData('movie');
        $this->assertSame('Aflaam', $selectedMovie['selected_provider']);
        $this->assertSame(['Aflaam', 'TopCinema'], array_keys($selectedMovie['sources']));
        $this->assertSame(['TopCinema'], $selectedMovie['metadata_provenance']['director']);
    }

    public function test_import_form_invokes_oracle_handoff_with_sources_and_quality_but_not_preview_media_url(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $token = Crypt::encryptString(json_encode([
            'title' => 'Joker (2019)', 'original_title' => 'Joker', 'year' => '2019',
            'sources' => [
                'Aflaam' => 'https://aflaam.com/movie/920/joker',
                'TopCinema' => 'https://web6.topcinema.fan/joker-2019/',
            ],
            'metadata_providers' => ['Aflaam', 'TopCinema'],
            'metadata_provenance' => ['director' => ['TopCinema']],
            'download_variants' => [[
                'quality' => '720p', 'server' => 'af2.dl365s.com',
                'url' => 'https://af2.dl365s.com/joker.mp4?temporary=preview',
            ]],
        ], JSON_THROW_ON_ERROR));
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->withArgs(function (string $action, string $input): bool {
            $payload = json_decode($input, true);

            return $action === 'handoff'
                && $payload['preferred_quality'] === '720p'
                && $payload['sources']['Aflaam'] === 'https://aflaam.com/movie/920/joker'
                && $payload['sources']['TopCinema'] === 'https://web6.topcinema.fan/joker-2019/'
                && $payload['metadata_provenance']['director'] === ['TopCinema']
                && ! array_key_exists('media_url', $payload)
                && ! array_key_exists('download_variants', $payload)
                && ! str_contains($input, 'temporary=preview');
        })->andReturn([
            'accepted' => true,
            'import_id' => 74,
            'queue_status' => 'queued',
            'provider' => 'Aflaam',
            'quality' => '720p',
        ]);

        $this->actingAs($admin)->post(route('admin.library.movies.import'), [
            'candidate' => $token,
            'variant' => 0,
        ])->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHas('status', 'Movie import accepted. It will be playable after the downloaded file is verified.');

        $this->assertDatabaseCount('movie_imports', 0);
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
        $browser->shouldReceive('run')->once()->with('search', 'Joker', 'Aflaam,MyCima,TopCinema')
            ->andReturn(['results' => [], 'providers' => [
                ['name' => 'TopCinema', 'status' => 'NO_RESULTS'],
            ]]);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()->assertSee('YOUR LIBRARY')->assertSee(route('admin.library.movies.show', $movie));
    }

    public function test_provider_failures_are_included_in_search_diagnostics(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Log::spy();
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker 2019', 'Aflaam,MyCima,TopCinema')->andReturn([
            'results' => [],
            'providers' => [
                ['name' => 'TopCinema', 'status' => 'PROVIDER_ERROR', 'message' => 'Provider API returned HTTP 503.'],
            ],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker 2019']))
            ->assertOk()
            ->assertSee('Provider error details')
            ->assertSee('TopCinema: Provider API returned HTTP 503.', false);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Movie metadata providers were unavailable.'
                && count($context['provider_errors'] ?? []) === 1
                && is_string($context['diagnostic_id'] ?? null));
    }

    public function test_no_result_diagnostic_names_the_provider_that_returned_no_cards(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = $this->mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Ride Along', 'Aflaam,MyCima,TopCinema')->andReturn([
            'results' => [],
            'providers' => [
                ['name' => 'MyCima', 'status' => 'NO_RESULTS_RETURNED'],
                ['name' => 'TopCinema', 'status' => 'NO_RESULTS'],
            ],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Ride Along']))
            ->assertOk()
            ->assertSee('MyCima returned no movie result cards for this search.')
            ->assertSee('TopCinema returned no movie result cards for this search.');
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
