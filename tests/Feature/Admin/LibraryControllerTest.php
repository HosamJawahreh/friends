<?php

namespace Tests\Feature\Admin;

use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class LibraryControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_overview_shows_recent_imports_and_accounts_awaiting_setup(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        User::factory()->create(['password_change_required' => true]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Recent movie import',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.example/recent-movie',
            'status' => 'running',
            'progress_percent' => 45,
        ]);
        SeriesImport::factory()->for($admin, 'user')->create([
            'title' => 'Recent series import',
            'status' => 'complete',
            'progress_percent' => 100,
        ]);
        SeriesImport::factory()->for($admin, 'user')->create([
            'title' => 'Failed series import',
            'status' => 'failed',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.index'))
            ->assertOk()
            ->assertSee('Your library,')
            ->assertSee('Recent movie import')
            ->assertSee('Recent series import')
            ->assertSee('Failed series import')
            ->assertSee('Running')
            ->assertSee('Complete')
            ->assertSee('1 failed import')
            ->assertSee('1 awaiting password setup')
            ->assertSee('Import activity')
            ->assertSee('Manage people');
    }

    public function test_movie_search_filters_and_pagination_preserves_the_query(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        foreach (range(1, 13) as $number) {
            $this->createMovie([
                'title' => sprintf('Library Match %02d', $number),
                'filename' => sprintf('library-match-%02d.mp4', $number),
            ]);
        }

        $this->createMovie([
            'title' => 'Unrelated Movie',
            'filename' => 'unrelated-movie.mp4',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create', ['q' => 'Library Match', 'page' => 2]))
            ->assertOk()
            ->assertSee('Library Match 01</strong>', false)
            ->assertDontSee('Library Match 13</strong>', false)
            ->assertSee('Showing 13&ndash;13 of 13 movies', false)
            ->assertSee('q=Library%20Match&amp;page=1', false);
    }

    public function test_movie_search_matches_uploaded_file_names(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->createMovie([
            'title' => 'Unrelated Movie',
            'filename' => 'family-favorites.mp4',
        ]);
        $this->createMovie([
            'title' => 'Another Movie',
            'filename' => 'another-movie.mp4',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create', ['q' => 'family-favorites']))
            ->assertOk()
            ->assertSee('Unrelated Movie</strong>', false)
            ->assertDontSee('Another Movie</strong>', false);
    }

    public function test_movie_studio_renders_three_tabs_with_find_movies_active_by_default(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee('role="tablist" aria-label="Movie studio sections"', false)
            ->assertSee('id="movie-studio-tab-find" type="button" role="tab"', false)
            ->assertSee('aria-selected="true"', false)
            ->assertSee('aria-controls="movie-studio-panel-find" aria-selected="true"', false)
            ->assertSee('data-studio-panel="find"', false)
            ->assertSee('data-studio-panel="upload"', false)
            ->assertSee('data-studio-panel="collection"', false)
            ->assertSee('movie-studio-panel-upload" role="tabpanel"', false)
            ->assertSee('movie-studio-panel-collection" role="tabpanel"', false)
            ->assertSee('hidden >', false)
            ->assertSee('MOVIE NIGHT · PRIVATE COLLECTION')
            ->assertSee('IN YOUR COLLECTION')
            ->assertSee('name="tab" value="collection"', false)
            ->assertSee('data-import-empty', false)
            ->assertSee('No recent downloads right now.');
    }

    public function test_movie_studio_opens_the_requested_tab(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create', ['tab' => 'collection']))
            ->assertOk()
            ->assertSee('aria-controls="movie-studio-panel-collection" aria-selected="true"', false)
            ->assertSee('data-studio-panel="find"', false)
            ->assertSee('hidden >', false)
            ->assertSee('data-studio-panel="collection"', false);
    }

    public function test_recent_movie_downloads_render_active_and_failed_imports(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        foreach (['queued' => 'Queued download', 'running' => 'Running download', 'complete' => 'Finished download', 'failed' => 'Failed download'] as $status => $title) {
            MovieImport::query()->create([
                'user_id' => $admin->id,
                'title' => $title,
                'source' => 'QFilm',
                'source_url' => 'https://qfilm.example/'.$status,
                'status' => $status,
            ]);
        }

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee('Queued download')
            ->assertSee('Running download')
            ->assertDontSee('Finished download')
            ->assertSee('Failed download');
    }

    public function test_recent_downloads_offer_removal_for_cancelled_imports(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Cancelled download',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.example/cancelled',
            'status' => 'cancelled',
            'phase' => 'Cancelled',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee('Cancelled download')
            ->assertSee('Remove cancelled import');
    }

    public function test_absolute_node_path_does_not_make_import_tools_unready(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->once()->with('ffmpeg')->andReturn('/usr/bin/ffmpeg');
        $finder->shouldReceive('find')->once()->with('ffprobe')->andReturn('/usr/bin/ffprobe');
        $this->app->instance(ExecutableFinder::class, $finder);

        config([
            'movie_imports.node' => '/opt/alt/alt-nodejs22/root/usr/bin/node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertDontSee('Automatic imports need Node, Chrome, FFmpeg and FFprobe on this server');
    }

    public function test_series_search_and_pagination_keep_all_series_available_for_upload(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        foreach (range(1, 13) as $number) {
            Series::factory()->create([
                'title' => sprintf('Series Collection %02d', $number),
                'slug' => sprintf('series-collection-%02d', $number),
            ]);
        }

        $otherSeries = Series::factory()->create([
            'title' => 'Other Series',
            'slug' => 'other-series',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.series.create', ['q' => 'Series Collection', 'page' => 2, 'tab' => 'collection']))
            ->assertOk()
            ->assertSee('aria-controls="series-studio-panel-collection" aria-selected="true"', false)
            ->assertSee('Series Collection 13</strong>', false)
            ->assertDontSee('Series Collection 01</strong>', false)
            ->assertSee('Other Series')
            ->assertSee('value="'.$otherSeries->id.'" data-season-count="1"', false)
            ->assertSee('Showing 13&ndash;13 of 13 series', false)
            ->assertSee('q=Series%20Collection&amp;tab=collection&amp;page=1', false);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createMovie(array $attributes = []): Movie
    {
        $filename = $attributes['filename'] ?? 'private-movie.mp4';

        return Movie::query()->create([
            'title' => 'Private Movie',
            'description' => 'A private movie.',
            'filename' => $filename,
            'disk_path' => 'movies/'.$filename,
            'poster_path' => null,
            'file_size_bytes' => 10,
            'is_available' => true,
            ...$attributes,
        ]);
    }
}
