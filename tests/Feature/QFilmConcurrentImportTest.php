<?php

namespace Tests\Feature;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\MovieImportConcurrencySlots;
use App\Support\MovieImportProcessInspector;
use App\Support\MovieImportProcessLauncher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QFilmConcurrentImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_imports.providers.akwam_enabled' => false]);
    }

    public function test_four_import_slots_allow_parallel_downloads_and_a_waiting_import_takes_a_released_slot(): void
    {
        config(['movie_imports.max_concurrent_processes' => 4]);
        $slots = app(MovieImportConcurrencySlots::class);
        $heldSlots = [];

        try {
            for ($index = 0; $index < 4; $index++) {
                $heldSlots[] = $slots->tryAcquire();
            }
            foreach ($heldSlots as $slot) {
                $this->assertIsResource($slot);
            }
            $this->assertNull($slots->tryAcquire());

            $slots->release($heldSlots[0]);
            $promoted = $slots->tryAcquire();
            $this->assertIsResource($promoted);
            $slots->release($promoted);
        } finally {
            foreach ($heldSlots as $slot) {
                $slots->release($slot);
            }
        }
    }

    public function test_process_inspection_uses_ps_and_matches_the_import_id(): void
    {
        Process::fake(fn () => Process::result(
            output: '/usr/local/php83/bin/php artisan friends:movie-import 42',
        ));
        $inspector = app(MovieImportProcessInspector::class);

        $this->assertTrue($inspector->isRunning(8172, 42));
        $this->assertFalse($inspector->isRunning(8172, 43));
    }

    public function test_qfilm_search_remains_available_while_all_download_slots_are_occupied(): void
    {
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/2e4b1526d">The Equalizer</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response('<script type="application/ld+json">{"@type":"Movie","name":"The Equalizer","dateCreated":"2014"}</script>', 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/real720_h">720p 1.2 GB</a>', 200),
            'v3-cinemeta.strem.io/catalog/movie/top/*' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();
        config(['movie_imports.max_concurrent_processes' => 2]);
        $slots = app(MovieImportConcurrencySlots::class);
        $first = $slots->tryAcquire();
        $second = $slots->tryAcquire();
        $admin = User::factory()->create(['is_admin' => true]);

        try {
            $this->assertIsResource($first);
            $this->assertIsResource($second);
            $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
                ->assertOk()->assertSee('The Equalizer')->assertSee('Available qualities')->assertDontSee('QFilm');
        } finally {
            $slots->release($first);
            $slots->release($second);
        }
    }

    public function test_source_search_requests_do_not_consume_the_import_delete_limit(): void
    {
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/2e4b1526d">The Equalizer</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response('<script type="application/ld+json">{"@type":"Movie","name":"The Equalizer","dateCreated":"2014"}</script>', 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/real720_h">720p 1.2 GB</a>', 200),
            'v3-cinemeta.strem.io/catalog/movie/top/*' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();
        config(['movie_imports.providers.akwam_enabled' => false]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = $this->createImport($admin, 'Cancelled Movie (2014)', 'cancelled');

        for ($request = 0; $request < 10; $request++) {
            $this->actingAs($admin)
                ->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
                ->assertOk();
        }

        $this->actingAs($admin)
            ->delete(route('admin.library.movies.imports.destroy', $import))
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHas('status', 'Cancelled import removed.');

        $this->assertDatabaseMissing('movie_imports', ['id' => $import->id]);
    }

    public function test_import_status_refresh_reports_each_imports_progress_independently(): void
    {
        config(['movie_imports.max_concurrent_processes' => 3]);
        $admin = User::factory()->create(['is_admin' => true]);
        $first = $this->createImport($admin, 'The Equalizer (2014)', 'running', [
            'selected_quality' => '720p',
            'downloaded_bytes' => 500_000_000,
            'total_bytes' => 1_000_000_000,
            'progress_percent' => 47,
            'phase' => 'Downloading',
        ]);
        $second = $this->createImport($admin, 'Another Movie (2020)', 'queued', [
            'downloaded_bytes' => 0,
            'total_bytes' => null,
            'progress_percent' => 0,
            'phase' => 'Queued',
            'source_metadata' => ['selected_quality' => '480p'],
        ]);
        $complete = $this->createImport($admin, 'Completed Movie (2019)', 'complete', [
            'progress_percent' => 100,
            'phase' => 'Complete',
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk();

        $this->assertSame(['limit' => 3, 'active' => 1, 'queued' => 1], $response->json('download_capacity'));
        $imports = collect($response->json('imports'))->keyBy('id');
        $this->assertSame('The Equalizer (2014)', $imports[$first->id]['title']);
        $this->assertSame(route('admin.library.movies.imports.destroy', $first), $imports[$first->id]['remove_url']);
        $this->assertTrue($imports[$first->id]['can_auto_remove']);
        $this->assertSame(47, $imports[$first->id]['progress_percent']);
        $this->assertSame(500_000_000, $imports[$first->id]['downloaded_bytes']);
        $this->assertSame(1_000_000_000, $imports[$first->id]['total_bytes']);
        $this->assertSame('720p', $imports[$first->id]['quality']);
        $this->assertSame(0, $imports[$second->id]['progress_percent']);
        $this->assertSame('480p', $imports[$second->id]['quality']);
        $this->assertArrayNotHasKey($complete->id, $imports->all());
    }

    public function test_import_status_only_shows_the_current_users_download_progress(): void
    {
        $owner = User::factory()->create(['is_admin' => false, 'can_add_movies' => true]);
        $other = User::factory()->create(['is_admin' => false, 'can_add_movies' => true]);
        $owned = $this->createImport($owner, 'Owned download', 'running');
        $otherImport = $this->createImport($other, 'Other download', 'running');

        $response = $this->actingAs($owner)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk();

        $this->assertSame([$owned->id], array_column($response->json('imports'), 'id'));
        $this->assertDatabaseHas('movie_imports', ['id' => $otherImport->id, 'status' => 'running']);
    }

    public function test_cancelling_one_import_does_not_change_another_import(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $cancelled = $this->createImport($admin, 'The Equalizer (2014)', 'running');
        $active = $this->createImport($admin, 'Another Movie (2020)', 'running');

        $this->actingAs($admin)->delete(route('admin.library.movies.imports.destroy', $cancelled))
            ->assertRedirect(route('admin.library.movies.create'));

        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame('running', $active->fresh()->status);
    }

    public function test_cancelled_import_can_be_removed(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $cancelled = $this->createImport($admin, 'Cancelled Movie (2014)', 'cancelled');

        $this->actingAs($admin)->delete(route('admin.library.movies.imports.destroy', $cancelled))
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHas('status', 'Cancelled import removed.');

        $this->assertDatabaseMissing('movie_imports', ['id' => $cancelled->id]);
    }

    public static function automaticallyRemovableMovieImportStatuses(): array
    {
        return [
            'failed' => ['failed'],
            'cancelled' => ['cancelled'],
        ];
    }

    #[DataProvider('automaticallyRemovableMovieImportStatuses')]
    public function test_json_removes_terminal_movie_imports(string $status): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = $this->createImport($admin, 'The Equalizer (2014)', $status);

        $this->actingAs($admin)
            ->deleteJson(route('admin.library.movies.imports.destroy', $import))
            ->assertOk()
            ->assertJsonPath('removed', true);

        $this->assertDatabaseMissing('movie_imports', ['id' => $import->id]);
    }

    public function test_admin_status_does_not_mark_another_users_import_for_automatic_removal(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['can_add_movies' => true]);
        $owned = $this->createImport($admin, 'Admin movie', 'failed');
        $other = $this->createImport($member, 'Member movie', 'failed');

        $response = $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk();

        $imports = collect($response->json('imports'))->keyBy('id');
        $this->assertTrue($imports[$owned->id]['can_auto_remove']);
        $this->assertFalse($imports[$other->id]['can_auto_remove']);
    }

    public function test_status_refresh_marks_a_missing_import_process_as_failed_and_retryable(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = $this->createImport($admin, 'The Equalizer (2014)', 'running', ['process_id' => 2_000_000_000]);

        $response = $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk();

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertNull($import->fresh()->process_id);
        $this->assertStringContainsString('exited unexpectedly', $import->fresh()->error);
        $this->assertTrue(collect($response->json('imports'))->firstWhere('id', $import->id)['can_start']);
    }

    public function test_status_refresh_recovers_a_queued_import_that_no_process_claimed(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = $this->createImport($admin, 'The Equalizer (2014)', 'queued');
        DB::table('movie_imports')->where('id', $import->getKey())->update(['updated_at' => now()->subMinutes(2)]);

        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))->assertOk();

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertStringContainsString('did not claim this import', $import->fresh()->error);
    }

    public function test_failed_qfilm_import_retry_launches_a_new_independent_process(): void
    {
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->with(\Mockery::on(fn (MovieImport $import): bool => $import->status === 'queued'))->andReturn(8172);
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = $this->createImport($admin, 'The Equalizer (2014)', 'failed', [
            'source_metadata' => [
                'selected_quality' => '720p',
                'selected_download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
            ],
        ]);

        $this->actingAs($admin)->postJson(route('admin.library.movies.imports.start', $import))
            ->assertAccepted()->assertJsonPath('status', 'queued')->assertJsonPath('import_id', $import->id);

        $this->assertSame('queued', $import->fresh()->status);
        $this->assertNull($import->fresh()->process_id);
    }

    public function test_non_qfilm_import_cannot_be_restarted(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = $this->createImport($admin, 'Old Provider Movie', 'failed', ['source' => 'Legacy']);

        $this->actingAs($admin)->postJson(route('admin.library.movies.imports.start', $import))
            ->assertStatus(410);

        $this->assertSame('failed', $import->fresh()->status);
    }

    public function test_legacy_queue_diagnostic_decodes_import_identity_without_unserializing_payloads(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = $this->createImport($admin, 'The Shawshank Redemption (1994)', 'failed');
        $payload = json_encode([
            'displayName' => ImportMovie::class,
            'data' => [
                'commandName' => ImportMovie::class,
                'command' => serialize(new ImportMovie((int) $import->getKey())),
            ],
        ], JSON_THROW_ON_ERROR);
        DB::table('jobs')->insert([
            'queue' => 'movie-imports',
            'payload' => $payload,
            'attempts' => 2,
            'available_at' => now()->timestamp,
            'created_at' => now()->subMinutes(5)->timestamp,
        ]);

        $this->artisan('friends:movie-import-diagnose', ['--title' => 'Shawshank'])
            ->expectsOutputToContain(ImportMovie::class)
            ->expectsOutputToContain((string) $import->getKey())
            ->expectsOutputToContain('300s')
            ->assertExitCode(0);
    }

    /** @param array<string, mixed> $attributes */
    private function createImport(User $admin, string $title, string $status, array $attributes = []): MovieImport
    {
        return MovieImport::query()->create(array_merge([
            'user_id' => $admin->getKey(),
            'title' => $title,
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.tv/movie/fixture',
            'status' => $status,
            'phase' => ucfirst($status),
            'progress_percent' => 0,
            'downloaded_bytes' => 0,
            'source_metadata' => ['selected_quality' => '720p'],
        ], $attributes));
    }
}
