<?php

namespace Tests\Feature;

use App\Jobs\ImportFilmohubSeries;
use App\Models\Episode;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\SeriesImportItem;
use App\Models\User;
use App\Support\PrivatePosterManager;
use App\Support\SeriesImportProcessLauncher;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

class SeriesImportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_with_series_access_can_queue_all_discovered_episodes_for_import(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response($this->seriesSearchEvent(), 200, [
                'Content-Type' => 'text/event-stream',
            ]),
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->seriesPage(), 200),
        ]);
        Http::preventStrayRequests();
        $launcher = \Mockery::mock(SeriesImportProcessLauncher::class);
        $launcher->shouldReceive('launch')
            ->once()
            ->with(\Mockery::on(fn (SeriesImport $import): bool => $import->status === 'queued' && $import->total_episodes === 4))
            ->andReturn(8172);
        $this->app->instance(SeriesImportProcessLauncher::class, $launcher);
        $member = User::factory()->create(['is_admin' => false, 'can_add_series' => true]);
        $this->actingAs($member)
            ->get(route('admin.library.series.create'))
            ->assertOk()
            ->assertSee('Series search and import')
            ->assertDontSee('Filmohub')
            ->assertDontSee('Create a series entry')
            ->assertDontSee('data-studio-tab="create"', false);
        $this->post(route('admin.library.series.store'), [
            'title' => 'Unauthorized manual series',
            'season_count' => 1,
        ])->assertForbidden();

        $search = $this->get(route('admin.library.series.import.search').'?query=Sherlock&inline=1');
        $search->assertOk()
            ->assertViewIs('admin.library.series-import-search-results')
            ->assertSee(route('home').'#movie-search', false)
            ->assertSee(route('admin.library.series.imports.store'), false)
            ->assertSee('data-series-home-import', false)
            ->assertSee('Downloadable episodes: 4')
            ->assertSee('Download this series')
            ->assertDontSee('Filmohub');
        $candidate = $search->viewData('results')[0]['candidate_token'];

        $response = $this->postJson(route('admin.library.series.imports.store'), [
            'candidate' => $candidate,
            'inline' => '1',
        ]);

        $response->assertAccepted()
            ->assertJsonPath('title', 'Sherlock')
            ->assertJsonPath('status', 'queued');
        $series = Series::query()->where('slug', 'sherlock')->firstOrFail();
        $import = SeriesImport::query()->sole();
        $this->assertSame('Sherlock', $series->title);
        $this->assertSame('A consulting detective solves crimes.', $series->description);
        $this->assertSame(2, $series->season_count);
        $this->assertSame(4, $import->total_episodes);
        $this->assertSame($member->id, $import->user_id);
        $this->assertSame('TMDb', $import->source_metadata['metadata_field_sources']['description']);
        $this->assertDatabaseCount('series_import_items', 4);
        $this->assertDatabaseHas('series_import_items', [
            'series_import_id' => $import->id,
            'season_number' => 2,
            'episode_number' => 1,
            'status' => 'queued',
        ]);
        $this->assertDatabaseHas('series_import_items', [
            'series_import_id' => $import->id,
            'season_number' => 2,
            'episode_number' => 2,
            'status' => 'queued',
        ]);
    }

    public function test_series_search_hides_results_without_downloadable_episodes(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response($this->seriesSearchEvent(), 200, [
                'Content-Type' => 'text/event-stream',
            ]),
            'www.filmohub.com/foreign/tv/sherlock' => Http::response('<html><body><h1>Sherlock</h1></body></html>'),
        ]);
        Http::preventStrayRequests();
        $member = User::factory()->create(['is_admin' => false, 'can_add_series' => true]);

        $this->actingAs($member)
            ->get(route('admin.library.series.import.search').'?query=Sherlock&inline=1')
            ->assertOk()
            ->assertViewHas('results', [])
            ->assertSee('No downloadable series matched this search.')
            ->assertDontSee('source-result-card', false)
            ->assertDontSee('Download this series');
    }

    public function test_series_search_keeps_downloadable_matches_when_other_results_have_no_resources(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response($this->seriesSearchEventWithTwoResults(), 200, [
                'Content-Type' => 'text/event-stream',
            ]),
            'www.filmohub.com/foreign/tv/sherlock-no-download' => Http::response('<html><body><h1>Sherlock</h1></body></html>'),
            'www.filmohub.com/foreign/tv/sherlock-download' => Http::response($this->seriesPage()),
        ]);
        Http::preventStrayRequests();
        $member = User::factory()->create(['is_admin' => false, 'can_add_series' => true]);

        $this->actingAs($member)
            ->get(route('admin.library.series.import.search').'?query=Sherlock&inline=1')
            ->assertOk()
            ->assertViewHas('results', static fn (array $results): bool => count($results) === 1
                && $results[0]['source_url'] === 'https://www.filmohub.com/foreign/tv/sherlock-download'
                && $results[0]['downloadable_episode_count'] === 4)
            ->assertSee('Downloadable episodes: 4')
            ->assertDontSee('sherlock-no-download');
    }

    public function test_series_import_returns_409_when_downloadable_episodes_disappear_after_search(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response($this->seriesSearchEvent(), 200, [
                'Content-Type' => 'text/event-stream',
            ]),
            'www.filmohub.com/foreign/tv/sherlock' => Http::sequence()
                ->push($this->seriesPage())
                ->push('<html><body><h1>Sherlock</h1></body></html>'),
        ]);
        Http::preventStrayRequests();
        $member = User::factory()->create(['is_admin' => false, 'can_add_series' => true]);
        $search = $this->actingAs($member)
            ->get(route('admin.library.series.import.search').'?query=Sherlock&inline=1')
            ->assertOk();

        $this->postJson(route('admin.library.series.imports.store'), [
            'candidate' => $search->viewData('results')[0]['candidate_token'],
        ])->assertConflict()
            ->assertJsonPath('message', 'No downloadable episodes are currently available for this series. Search again.');

        $this->assertDatabaseMissing('series', ['title' => 'Sherlock']);
        $this->assertDatabaseMissing('series_imports', ['title' => 'Sherlock']);
    }

    public function test_series_import_job_saves_the_catalog_poster_privately(): void
    {
        Storage::fake('local');
        Http::fake([
            'www.filmohub.com/api/img*' => Http::response(
                File::get(public_path('images/hero/central-perk-cafe.webp')),
                200,
                ['Content-Type' => 'image/webp'],
            ),
        ]);
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin);
        $sourceMetadata = $state['import']->source_metadata;
        $sourceMetadata['poster_url'] = 'https://www.filmohub.com/api/img?p=sherlock';
        $sourceMetadata['tmdb_id'] = 19885;
        $sourceMetadata['description'] = 'Official Sherlock overview.';
        $state['import']->update([
            'status' => 'starting',
            'process_id' => getmypid(),
            'source_metadata' => $sourceMetadata,
        ]);

        app()->call([new ImportFilmohubSeries($state['import']->id), 'handle']);

        $this->assertSame('series/sherlock/poster.webp', $state['import']->series->fresh()->poster_path);
        $this->assertSame('Official Sherlock overview.', $state['import']->series->fresh()->description);
        Storage::disk('local')->assertExists('series/sherlock/poster.webp');
        Http::assertSentCount(1);
    }

    public function test_admins_can_refresh_a_series_poster_for_an_existing_import(): void
    {
        Storage::fake('local');
        Http::fake([
            'www.filmohub.com/api/img*' => Http::response(
                File::get(public_path('images/hero/central-perk-cafe.webp')),
                200,
                ['Content-Type' => 'image/webp'],
            ),
            'www.filmohub.com/api/search/stream*' => Http::response(
                $this->seriesMetadataEvent('Official Sherlock overview.'),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin);
        $sourceMetadata = $state['import']->source_metadata;
        $sourceMetadata['tmdb_id'] = 19885;
        $sourceMetadata['description'] = 'Old Sherlock overview.';
        $sourceMetadata['poster_url'] = 'https://www.filmohub.com/api/img?p=sherlock';
        $state['import']->update(['source_metadata' => $sourceMetadata]);

        $this->actingAs($admin)
            ->from(route('admin.library.index'))
            ->post(route('admin.library.series.imports.refresh-poster', $state['import']))
            ->assertRedirect(route('admin.library.index'))
            ->assertSessionHas('status', 'Official series metadata and poster refreshed.');

        $this->assertSame('series/sherlock/poster.webp', $state['import']->series->fresh()->poster_path);
        $this->assertSame('Official Sherlock overview.', $state['import']->series->fresh()->description);
        $this->assertSame('available', $state['import']->fresh()->source_metadata['poster_status']);
        Storage::disk('local')->assertExists('series/sherlock/poster.webp');
        Http::assertSentCount(2);
    }

    #[DataProvider('terminalSeriesImportStatuses')]
    public function test_import_owners_can_remove_terminal_or_unresolved_complete_imports_without_removing_episodes(string $status): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false, 'can_add_series' => true]);
        $state = $this->completedSubtitleEpisodes($member);
        $state['import']->update(['status' => $status, 'process_id' => null]);
        $temporaryPath = 'series/.imports/'.$state['import']->id.'/S01E01.partial.mp4';
        Storage::disk('local')->put($temporaryPath, 'partial transfer');

        $this->actingAs($member)
            ->from(route('admin.library.series.create'))
            ->delete(route('admin.library.series.imports.destroy', $state['import']))
            ->assertRedirect(route('admin.library.series.create'))
            ->assertSessionHas('status', 'Series import removed. Completed episodes were preserved.');

        $this->assertDatabaseMissing('series_imports', ['id' => $state['import']->id]);
        $this->assertDatabaseMissing('series_import_items', ['series_import_id' => $state['import']->id]);
        $this->assertModelExists($state['episodes'][0]->fresh());
        $this->assertModelExists($state['import']->series->fresh());
        Storage::disk('local')->assertMissing($temporaryPath);
        Storage::disk('local')->assertExists($state['episodes'][0]->disk_path);
    }

    public static function terminalSeriesImportStatuses(): array
    {
        return [
            'partial imports' => ['partial'],
            'failed imports' => ['failed'],
            'cancelled imports' => ['cancelled'],
            'completed imports with subtitle issues' => ['complete'],
        ];
    }

    public function test_admins_cancel_active_series_imports_instead_of_removing_them(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin);
        $state['import']->update(['status' => 'running', 'process_id' => null]);

        $this->actingAs($admin)
            ->from(route('admin.library.index'))
            ->delete(route('admin.library.series.imports.destroy', $state['import']))
            ->assertRedirect(route('admin.library.index'))
            ->assertSessionHas('status', 'Series import canceled.');

        $this->assertDatabaseHas('series_imports', [
            'id' => $state['import']->id,
            'status' => 'cancelled',
        ]);
        $this->assertModelExists($state['episodes'][0]->fresh());
        Storage::disk('local')->assertExists($state['episodes'][0]->disk_path);
    }

    public function test_members_cannot_remove_series_imports(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin);
        $state['import']->update(['status' => 'failed', 'process_id' => null]);
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->delete(route('admin.library.series.imports.destroy', $state['import']))
            ->assertNotFound();

        $seriesContributor = User::factory()->create(['is_admin' => false, 'can_add_series' => true]);
        $this->actingAs($seriesContributor)
            ->delete(route('admin.library.series.imports.destroy', $state['import']))
            ->assertNotFound();
        $this->post(route('admin.library.series.imports.retry-subtitles', $state['import']))
            ->assertNotFound();

        $this->assertModelExists($state['import']);
    }

    public function test_members_cannot_start_a_series_import(): void
    {
        Http::preventStrayRequests();
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->post(route('admin.library.series.imports.store'), [
                'candidate' => 'not-a-valid-token',
            ])
            ->assertRedirect();

        $this->assertDatabaseCount('series_imports', 0);
    }

    public function test_stale_unclaimed_series_import_is_marked_failed(): void
    {
        $this->travelTo('2026-12-26 12:00:00');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();
        $import = SeriesImport::factory()->create([
            'user_id' => $admin->id,
            'series_id' => $series->id,
            'status' => 'queued',
            'process_id' => null,
        ]);
        $item = $import->items()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'status' => 'queued',
        ]);
        $this->travel(2)->minutes();

        $this->actingAs($admin)
            ->getJson(route('admin.library.series.imports.status'))
            ->assertOk()
            ->assertJsonCount(1, 'imports')
            ->assertJsonPath('imports.0.status', 'failed')
            ->assertJsonPath('imports.0.remove_url', route('admin.library.series.imports.destroy', $import))
            ->assertJsonPath('imports.0.can_auto_remove', true)
            ->assertJsonPath('imports.0.items.0.status', 'failed');

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertStringContainsString('did not claim', $import->fresh()->error);
        $this->assertSame('failed', $item->fresh()->status);
    }

    public static function automaticallyRemovableSeriesImportStatuses(): array
    {
        return [
            'failed' => ['failed'],
            'cancelled' => ['cancelled'],
        ];
    }

    #[DataProvider('automaticallyRemovableSeriesImportStatuses')]
    public function test_json_removes_terminal_series_imports(string $status): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin);
        $state['import']->update(['status' => $status, 'process_id' => null]);

        $this->actingAs($admin)
            ->deleteJson(route('admin.library.series.imports.destroy', $state['import']))
            ->assertOk()
            ->assertJsonPath('removed', true);

        $this->assertDatabaseMissing('series_imports', ['id' => $state['import']->id]);
        $this->assertModelExists($state['episodes'][0]->fresh());
    }

    public function test_series_import_status_is_limited_to_owned_imports_that_need_attention(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['can_add_series' => true]);
        $state = $this->completedSubtitleEpisodes($member);
        $other = User::factory()->create(['can_add_series' => true]);

        $otherImport = SeriesImport::factory()->create([
            'user_id' => $other->id,
            'series_id' => $state['import']->series_id,
            'status' => 'complete',
            'source_metadata' => ['original_language' => 'en'],
        ]);
        $otherImport->items()->create([
            'season_number' => 9,
            'episode_number' => 1,
            'title' => 'Another episode',
            'status' => 'complete',
            'subtitle_status' => 'no_match',
        ]);

        $cleanImport = SeriesImport::factory()->create([
            'user_id' => $member->id,
            'series_id' => $state['import']->series_id,
            'status' => 'complete',
            'source_metadata' => ['original_language' => 'en'],
        ]);
        $cleanImport->items()->create([
            'season_number' => 9,
            'episode_number' => 2,
            'title' => 'Subtitled episode',
            'status' => 'complete',
            'subtitle_status' => 'attached',
        ]);

        $this->actingAs($member)
            ->getJson(route('admin.library.series.imports.status'))
            ->assertOk()
            ->assertJsonCount(1, 'imports')
            ->assertJsonPath('imports.0.id', $state['import']->id)
            ->assertJsonPath('imports.0.can_retry_subtitles', true);
    }

    public function test_members_can_mark_subtitle_issues_complete_without_removing_episodes(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['can_add_series' => true]);
        $state = $this->completedSubtitleEpisodes($member);

        $this->actingAs($member)
            ->from(route('admin.library.series.create'))
            ->post(route('admin.library.series.imports.mark-subtitles-reviewed', $state['import']))
            ->assertRedirect(route('admin.library.series.create'))
            ->assertSessionHas('status', 'Subtitle issues marked as complete. Imported episodes were preserved.');

        $this->assertSame('dismissed', $state['items'][0]->fresh()->subtitle_status);
        $this->assertModelExists($state['episodes'][0]->fresh());
        $this->actingAs($member)
            ->getJson(route('admin.library.series.imports.status'))
            ->assertOk()
            ->assertJsonCount(0, 'imports');
    }

    public function test_members_cannot_remove_completed_imports_without_subtitle_issues(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['can_add_series' => true]);
        $state = $this->completedSubtitleEpisodes($member);
        $state['items'][0]->update(['subtitle_status' => 'attached']);
        $state['items'][1]->update(['subtitle_status' => 'skipped_arabic_source']);

        $this->actingAs($member)
            ->from(route('admin.library.series.create'))
            ->delete(route('admin.library.series.imports.destroy', $state['import']))
            ->assertRedirect(route('admin.library.series.create'))
            ->assertSessionHas('error', 'Only active, partial, failed, cancelled, or completed imports with subtitle issues can be removed.');

        $this->assertModelExists($state['import']->fresh());
        $this->assertModelExists($state['episodes'][0]->fresh());
    }

    public function test_admins_can_retry_missing_subtitles_without_redownloading_completed_episodes(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => function (Request $request): PromiseInterface {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $episodeNumber = (int) ($query['episode_number'] ?? 0);

                return Http::response(['subtitles' => [[
                    'language' => 'Arabic',
                    'season' => 1,
                    'episode' => $episodeNumber,
                    'release_name' => sprintf('Sherlock.S01E%02d.720p.BluRay.ar.srt', $episodeNumber),
                    'hi' => false,
                    'files' => [[
                        'file_name' => sprintf('Sherlock.S01E%02d.720p.BluRay.ar.srt', $episodeNumber),
                        'url' => sprintf('https://dl.subdl.com/subtitle/sherlock-s01e%02d', $episodeNumber),
                    ]],
                ]]], 200);
            },
            'dl.subdl.com/subtitle/sherlock-s01e01' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                200,
                ['Content-Type' => 'text/plain; charset=UTF-8'],
            ),
            'dl.subdl.com/subtitle/sherlock-s01e02' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nأهلا\n",
                200,
                ['Content-Type' => 'text/plain; charset=UTF-8'],
            ),
        ]);
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin);
        $launcher = \Mockery::mock(SeriesImportProcessLauncher::class);
        $launcher->shouldReceive('launch')
            ->once()
            ->with(\Mockery::on(fn (SeriesImport $import): bool => $import->status === 'queued'
                && $import->items()->where('status', 'queued')->count() === 2))
            ->andReturn(8173);
        $this->app->instance(SeriesImportProcessLauncher::class, $launcher);

        $this->actingAs($admin)
            ->getJson(route('admin.library.series.imports.status'))
            ->assertOk()
            ->assertJsonPath('imports.0.can_retry_subtitles', true);
        $response = $this->actingAs($admin)
            ->from(route('admin.library.index'))
            ->post(route('admin.library.series.imports.retry-subtitles', $state['import']));

        $response->assertRedirect(route('admin.library.index'))
            ->assertSessionHas('status', 'Arabic subtitle lookup queued for 2 completed episode(s).');
        $state['import']->refresh()->update([
            'status' => 'starting',
            'process_id' => getmypid(),
        ]);

        app()->call([new ImportFilmohubSeries($state['import']->id), 'handle']);

        $this->assertSame('complete', $state['import']->fresh()->status);
        foreach ($state['items'] as $index => $item) {
            $item->refresh();
            $episode = $state['episodes'][$index]->fresh();
            $expectedSubtitlePath = str_replace('.mp4', '.ar.srt', $episode->disk_path);

            $this->assertSame('complete', $item->status);
            $this->assertSame('attached', $item->subtitle_status);
            $this->assertSame($expectedSubtitlePath, $episode->subtitle_path);
            $this->assertSame('720p', $item->source_metadata['selected_quality']);
            $this->assertSame('SubDL', $item->source_metadata['subtitle_metadata']['provider']);
            Storage::disk('local')->assertExists($episode->disk_path);
            Storage::disk('local')->assertExists($expectedSubtitlePath);
        }
        Http::assertSentCount(4);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);

            return str_starts_with($request->url(), 'https://api.subdl.com/api/v1/subtitles')
                && ($parameters['api_key'] ?? null) === 'test-subdl-key';
        });
    }

    public function test_admins_can_queue_subtitle_retries_for_all_12_completed_episodes(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin, 12);
        $launcher = \Mockery::mock(SeriesImportProcessLauncher::class);
        $launcher->shouldReceive('launch')
            ->once()
            ->with(\Mockery::on(fn (SeriesImport $import): bool => $import->status === 'queued'
                && $import->items()->where('status', 'queued')->count() === 12))
            ->andReturn(8174);
        $this->app->instance(SeriesImportProcessLauncher::class, $launcher);

        $this->actingAs($admin)
            ->get(route('admin.library.series.create'))
            ->assertOk()
            ->assertSee('Retry missing Arabic subtitles');
        $this->post(route('admin.library.series.imports.retry-subtitles', $state['import']))
            ->assertRedirect()
            ->assertSessionHas('status', 'Arabic subtitle lookup queued for 12 completed episode(s).');

        $this->assertSame(12, $state['import']->items()->where('status', 'queued')->count());
    }

    public function test_subtitle_retry_leaves_completed_episode_complete_when_subdl_has_no_match(): void
    {
        Notification::fake();
        $this->travelTo('2026-01-01 00:00:00');
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::fake([
            'api.subdl.com/api/v1/subtitles*' => Http::response(['subtitles' => []], 200),
        ]);
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin);
        $item = $state['items'][0];
        $sourceMetadata = $item->source_metadata;
        $sourceMetadata['subtitle_only_retry'] = true;
        $item->update([
            'status' => 'queued',
            'source_metadata' => $sourceMetadata,
        ]);
        $state['import']->update([
            'status' => 'starting',
            'process_id' => getmypid(),
        ]);

        app()->call([new ImportFilmohubSeries($state['import']->id), 'handle']);

        $this->assertSame('complete', $item->fresh()->status);
        $this->assertSame('no_match', $item->fresh()->subtitle_status);
        $this->assertTrue($item->fresh()->source_metadata['subtitle_auto_retry_attempted']);
        $this->assertArrayNotHasKey('subtitle_auto_retry_after', $item->fresh()->source_metadata);
        $this->assertNull($state['episodes'][0]->fresh()->subtitle_path);
        Storage::disk('local')->assertExists($state['episodes'][0]->disk_path);
        Notification::assertNothingSent();
        Http::assertSentCount(1);
    }

    public function test_admins_can_queue_subtitle_retries_without_a_subdl_key(): void
    {
        config(['services.subdl.api_key' => null]);
        Storage::fake('local');
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true]);
        $state = $this->completedSubtitleEpisodes($admin);
        $launcher = \Mockery::mock(SeriesImportProcessLauncher::class);
        $launcher->shouldReceive('launch')
            ->once()
            ->with(\Mockery::on(fn (SeriesImport $import): bool => $import->status === 'queued'
                && $import->items()->where('status', 'queued')->count() === 2))
            ->andReturn(8175);
        $this->app->instance(SeriesImportProcessLauncher::class, $launcher);

        $response = $this->actingAs($admin)
            ->from(route('admin.library.index'))
            ->post(route('admin.library.series.imports.retry-subtitles', $state['import']));

        $response->assertRedirect(route('admin.library.index'))
            ->assertSessionHas('status', 'Arabic subtitle lookup queued for 2 completed episode(s).');
        $this->assertSame('queued', $state['import']->fresh()->status);
        $this->assertSame(2, $state['import']->items()->where('status', 'queued')->count());
    }

    public function test_members_can_retry_subtitles_for_their_own_completed_episodes(): void
    {
        config(['services.subdl.api_key' => 'test-subdl-key']);
        Storage::fake('local');
        Http::preventStrayRequests();
        $member = User::factory()->create(['is_admin' => false]);
        $state = $this->completedSubtitleEpisodes($member);

        $this->actingAs($member)
            ->post(route('admin.library.series.imports.retry-subtitles', $state['import']))
            ->assertRedirect(route('home'))
            ->assertSessionHas('status');

        $this->assertSame('queued', $state['import']->fresh()->status);
        $this->assertSame('queued', $state['items'][0]->fresh()->status);
    }

    #[DataProvider('subtitleCases')]
    public function test_filmohub_import_does_not_infer_subtitle_availability_from_audio_language(
        string $originalLanguage,
        string $expectedSubtitleStatus,
        ?string $expectedSubtitlePath,
        bool $failAdminNotification = false,
    ): void {
        $this->travelTo('2026-01-01 00:00:00');
        config([
            'mail.default' => 'array',
            'queue.default' => 'database',
        ]);
        Queue::fake();
        Storage::fake('local');
        Process::preventStrayProcesses();
        config([
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => '/etc/ssl/certs/ca-certificates.crt',
            'services.subsource.api_key' => 'test-subsource-key',
            'services.subsource.base_url' => 'https://api.subsource.net/api/v1',
            'services.subdl.api_key' => null,
        ]);
        $mediaUrl = 'https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv?token=fresh';
        $responses = [
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->oneEpisodePage($mediaUrl), 200),
            's3.dlofwar.top/series/*' => Http::response('', 206, [
                'Content-Type' => 'video/x-matroska',
                'Content-Range' => 'bytes 0-0/800000000',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
        ];
        $responses['api.subsource.net/api/v1/movies/search*'] = Http::response([
            'success' => true,
            'data' => [[
                'movieId' => 80279,
                'title' => 'Sherlock',
                'type' => 'tvseries',
                'releaseYear' => 2010,
                'imdbId' => 'tt1475582',
                'season' => 1,
            ]],
        ], 200);
        $responses['api.subsource.net/api/v1/subtitles?*'] = $expectedSubtitleStatus === 'no_match'
            ? Http::response([
                'success' => true,
                'data' => [],
                'pagination' => ['page' => 1, 'pages' => 1],
            ], 200)
            : Http::response([
                'success' => true,
                'data' => [[
                    'subtitleId' => 2826627,
                    'movieId' => 80279,
                    'language' => 'arabic',
                    'releaseInfo' => ['Sherlock.S01E01.720p.BluRay.ar.srt'],
                    'hearingImpaired' => false,
                ]],
                'pagination' => ['page' => 1, 'pages' => 1],
            ], 200);
        if ($expectedSubtitleStatus === 'attached') {
            $responses['api.subsource.net/api/v1/subtitles/2826627/download'] = Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                200,
                [
                    'Content-Type' => 'text/plain; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="Sherlock.S01E01.720p.BluRay.ar.srt"',
                ],
            );
        }
        Http::fake($responses);
        Http::preventStrayRequests();

        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
            'season_count' => 1,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create();
        if ($failAdminNotification) {
            Event::listen(MessageSending::class, function (MessageSending $event) use ($admin): void {
                static $failedOnce = false;
                if ($event->message->getTo()[0]->getAddress() === $admin->email && ! $failedOnce) {
                    $failedOnce = true;
                    throw new RuntimeException('Simulated mail transport failure.');
                }
            });
        }
        $import = SeriesImport::factory()->create([
            'user_id' => $admin->id,
            'series_id' => $series->id,
            'title' => 'Sherlock',
            'source_url' => 'https://www.filmohub.com/foreign/tv/sherlock',
            'status' => 'starting',
            'process_id' => getmypid(),
            'total_episodes' => 1,
            'source_metadata' => [
                'year' => 2010,
                'imdb_id' => 'tt1475582',
                'original_language' => $originalLanguage,
            ],
        ]);
        $item = $import->items()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'status' => 'queued',
        ]);
        $this->mock(PrivatePosterManager::class)
            ->shouldReceive('ensure')
            ->once()
            ->andReturn(['path' => null, 'source' => null, 'error' => null, 'warning' => null]);
        $ffmpegCommand = [];
        Process::fake(function ($process) use (&$ffmpegCommand) {
            $command = $process->command;
            $lastArgument = (string) $command[array_key_last($command)];
            if (in_array('-progress', $command, true)) {
                $ffmpegCommand = $command;
                $handle = fopen($lastArgument, 'wb');
                ftruncate($handle, 10_000_000);
                fclose($handle);

                return Process::result(output: "out_time_us=3600000000\ntotal_size=10000000\nprogress=end\n");
            }

            if (str_starts_with($lastArgument, 'https://')) {
                return Process::result(output: json_encode([
                    'format' => ['duration' => '3600'],
                    'streams' => [
                        ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
                        ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'per']],
                        ['index' => 2, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'eng']],
                        ['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'ass'],
                    ],
                ], JSON_THROW_ON_ERROR));
            }

            return Process::result(output: json_encode([
                'format' => ['duration' => '3600'],
                'streams' => [
                    ['codec_type' => 'video', 'codec_name' => 'h264'],
                    ['codec_type' => 'audio', 'codec_name' => 'aac'],
                ],
            ], JSON_THROW_ON_ERROR));
        });

        app()->call([new ImportFilmohubSeries($import->id), 'handle']);

        $episode = Episode::query()->where('series_id', $series->id)->sole();
        $this->assertSame('complete', $import->fresh()->status);
        $this->assertSame('complete', $item->fresh()->status);
        $this->assertSame($expectedSubtitleStatus, $item->fresh()->subtitle_status);
        $this->assertSame('series/sherlock/Season 01/Sherlock.S01E01.720p.Filmohub.mp4', $episode->disk_path);
        $this->assertSame($expectedSubtitlePath === null ? null : 'ar', $episode->subtitle_language);
        $this->assertContains('-sn', $ffmpegCommand);
        $this->assertContains('0:2', $ffmpegCommand);
        Storage::disk('local')->assertExists($episode->disk_path);
        if ($expectedSubtitlePath === null) {
            $this->assertNull($episode->subtitle_path);
        } else {
            Storage::disk('local')->assertExists($episode->subtitle_path);
        }
        if ($expectedSubtitleStatus === 'no_match') {
            $this->assertSame('2026-01-01T06:00:00+00:00', $item->fresh()->source_metadata['subtitle_auto_retry_after']);
        }
        $notificationRecipients = Mail::mailer()->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $message): string => $message->getEnvelope()->getRecipients()[0]->getAddress())
            ->all();
        sort($notificationRecipients);
        $expectedNotificationRecipients = [$admin->email, $member->email];
        if ($failAdminNotification) {
            $expectedNotificationRecipients = [$member->email];
        }
        sort($expectedNotificationRecipients);
        $this->assertSame($expectedNotificationRecipients, $notificationRecipients);
        $expectedNotifiedUserIds = $failAdminNotification
            ? [$member->id]
            : [$admin->id, $member->id];
        $this->assertSame(
            $expectedNotifiedUserIds,
            $import->fresh()->source_metadata['new_series_notifications_sent_to'],
        );
        if ($failAdminNotification) {
            $this->assertArrayNotHasKey('new_series_notification_sent_at', $import->fresh()->source_metadata);
            $this->artisan('friends:retry-library-completion-emails')->assertExitCode(0);

            $notificationRecipients = Mail::mailer()->getSymfonyTransport()->messages()
                ->map(fn (SentMessage $message): string => $message->getEnvelope()->getRecipients()[0]->getAddress())
                ->all();
            sort($notificationRecipients);
            $expectedNotificationRecipients = [$admin->email, $member->email];
            sort($expectedNotificationRecipients);
            $this->assertSame($expectedNotificationRecipients, $notificationRecipients);
            $sentUserIds = $import->fresh()->source_metadata['new_series_notifications_sent_to'];
            sort($sentUserIds);
            $expectedSentUserIds = [$admin->id, $member->id];
            sort($expectedSentUserIds);
            $this->assertSame(
                $expectedSentUserIds,
                $sentUserIds,
            );
            $this->assertArrayHasKey('new_series_notification_sent_at', $import->fresh()->source_metadata);
        } else {
            $this->assertArrayHasKey('new_series_notification_sent_at', $import->fresh()->source_metadata);
        }
        Queue::assertNothingPushed();
        Http::assertSentCount(match ($expectedSubtitleStatus) {
            'attached' => 5,
            'no_match' => 4,
            default => 2,
        });
    }

    public function test_retry_replaces_a_stale_episode_destination_before_finalizing(): void
    {
        Notification::fake();
        Storage::fake('local');
        Process::preventStrayProcesses();
        config([
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => '/etc/ssl/certs/ca-certificates.crt',
        ]);
        $mediaUrl = 'https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv';
        Http::fake([
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->oneEpisodePage($mediaUrl), 200),
            's3.dlofwar.top/series/*' => Http::response('', 206, [
                'Content-Type' => 'video/x-matroska',
                'Content-Range' => 'bytes 0-0/800000000',
                'Content-Length' => '1',
            ]),
        ]);
        Http::preventStrayRequests();

        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
            'season_count' => 1,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = SeriesImport::factory()->create([
            'user_id' => $admin->id,
            'series_id' => $series->id,
            'title' => 'Sherlock',
            'source_url' => 'https://www.filmohub.com/foreign/tv/sherlock',
            'status' => 'starting',
            'process_id' => getmypid(),
            'total_episodes' => 1,
            'source_metadata' => ['original_language' => 'ar'],
        ]);
        $item = $import->items()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'status' => 'queued',
        ]);
        $destination = 'series/sherlock/Season 01/Sherlock.S01E01.720p.Filmohub.mp4';
        Storage::disk('local')->put($destination, 'stale episode');
        $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'filename' => basename($destination),
            'disk_path' => $destination,
            'is_available' => false,
        ]);
        $this->mock(PrivatePosterManager::class)
            ->shouldReceive('ensure')
            ->once()
            ->andReturn(['path' => null, 'source' => null, 'error' => null, 'warning' => null]);

        Process::fake(function ($process) {
            $command = $process->command;
            $lastArgument = (string) $command[array_key_last($command)];
            if (in_array('-progress', $command, true)) {
                $handle = fopen($lastArgument, 'wb');
                ftruncate($handle, 10_000_000);
                fclose($handle);

                return Process::result(output: "out_time_us=3600000000\ntotal_size=10000000\nprogress=end\n");
            }

            if (str_starts_with($lastArgument, 'https://')) {
                return Process::result(output: json_encode([
                    'format' => ['duration' => '3600'],
                    'streams' => [
                        ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
                        ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'eng']],
                    ],
                ], JSON_THROW_ON_ERROR));
            }

            return Process::result(output: json_encode([
                'format' => ['duration' => '3600'],
                'streams' => [
                    ['codec_type' => 'video', 'codec_name' => 'h264'],
                    ['codec_type' => 'audio', 'codec_name' => 'aac'],
                ],
            ], JSON_THROW_ON_ERROR));
        });

        app()->call([new ImportFilmohubSeries($import->id), 'handle']);

        $this->assertSame('complete', $import->fresh()->status);
        $this->assertSame('complete', $item->fresh()->status);
        Storage::disk('local')->assertExists($destination);
        $this->assertNotSame('stale episode', Storage::disk('local')->get($destination));
        $this->assertTrue($series->episodes()
            ->where('season_number', 1)
            ->where('episode_number', 1)
            ->where('is_available', true)
            ->exists());
    }

    public function test_non_h264_source_is_normalized_before_libx264_encoding(): void
    {
        Notification::fake();
        Storage::fake('local');
        Process::preventStrayProcesses();
        config([
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => '/etc/ssl/certs/ca-certificates.crt',
        ]);
        $mediaUrl = 'https://s3.dlofwar.top/series/Sherlock.S03E01.720p.BluRay.SoftSub.mkv';
        Http::fake([
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->oneEpisodePage($mediaUrl), 200),
            's3.dlofwar.top/series/*' => Http::response('', 206, [
                'Content-Type' => 'video/x-matroska',
                'Content-Range' => 'bytes 0-0/800000000',
                'Content-Length' => '1',
            ]),
        ]);
        Http::preventStrayRequests();

        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
            'season_count' => 3,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = SeriesImport::factory()->create([
            'user_id' => $admin->id,
            'series_id' => $series->id,
            'title' => 'Sherlock',
            'source_url' => 'https://www.filmohub.com/foreign/tv/sherlock',
            'status' => 'starting',
            'process_id' => getmypid(),
            'total_episodes' => 1,
            'source_metadata' => ['original_language' => 'ar'],
        ]);
        $item = $import->items()->create([
            'season_number' => 3,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'status' => 'queued',
        ]);
        $this->mock(PrivatePosterManager::class)
            ->shouldReceive('ensure')
            ->once()
            ->andReturn(['path' => null, 'source' => null, 'error' => null, 'warning' => null]);

        $ffmpegCommand = [];
        Process::fake(function ($process) use (&$ffmpegCommand) {
            $command = $process->command;
            $lastArgument = (string) $command[array_key_last($command)];
            if (in_array('-progress', $command, true)) {
                $ffmpegCommand = $command;
                $handle = fopen($lastArgument, 'wb');
                ftruncate($handle, 10_000_000);
                fclose($handle);

                return Process::result(output: "out_time_us=3600000000\ntotal_size=10000000\nprogress=end\n");
            }

            if (str_starts_with($lastArgument, 'https://')) {
                return Process::result(output: json_encode([
                    'format' => ['duration' => '3600'],
                    'streams' => [
                        ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'hevc', 'profile' => 'Main 10', 'pix_fmt' => 'yuv420p10le', 'width' => 1280, 'height' => 534],
                        ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'eng']],
                    ],
                ], JSON_THROW_ON_ERROR));
            }

            return Process::result(output: json_encode([
                'format' => ['duration' => '3600'],
                'streams' => [
                    ['codec_type' => 'video', 'codec_name' => 'h264'],
                    ['codec_type' => 'audio', 'codec_name' => 'aac'],
                ],
            ], JSON_THROW_ON_ERROR));
        });

        app()->call([new ImportFilmohubSeries($import->id), 'handle']);

        $this->assertSame('complete', $import->fresh()->status);
        $this->assertSame('complete', $item->fresh()->status);
        $this->assertContains('libx264', $ffmpegCommand);
        $this->assertContains('scale=trunc(iw/2)*2:trunc(ih/2)*2:flags=lanczos,format=yuv420p,setsar=1', $ffmpegCommand);
        $this->assertContains('yuv420p', $ffmpegCommand);
        $this->assertContains('1', $ffmpegCommand);
    }

    public function test_episode_download_failures_include_sanitized_ffmpeg_diagnostics(): void
    {
        Notification::fake();
        Storage::fake('local');
        Process::preventStrayProcesses();
        config([
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => '/etc/ssl/certs/ca-certificates.crt',
        ]);
        $mediaUrl = 'https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv?token=private-token';
        Http::fake([
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->oneEpisodePage($mediaUrl), 200),
            's3.dlofwar.top/series/*' => Http::response('', 206, [
                'Content-Type' => 'video/x-matroska',
                'Content-Range' => 'bytes 0-0/800000000',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);
        Http::preventStrayRequests();
        Process::fake(function ($process) use ($mediaUrl) {
            $command = $process->command;
            $lastArgument = (string) $command[array_key_last($command)];

            if (in_array('-progress', $command, true)) {
                return Process::result(
                    errorOutput: 'HTTP error 503 while reading '.$mediaUrl,
                    exitCode: 1,
                );
            }

            if (str_starts_with($lastArgument, 'https://')) {
                return Process::result(output: json_encode([
                    'format' => ['duration' => '3600'],
                    'streams' => [
                        ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
                        ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'eng']],
                    ],
                ], JSON_THROW_ON_ERROR));
            }

            return Process::result(output: '{}');
        });

        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = SeriesImport::factory()->create([
            'user_id' => $admin->id,
            'series_id' => $series->id,
            'title' => 'Sherlock',
            'source_url' => 'https://www.filmohub.com/foreign/tv/sherlock',
            'status' => 'starting',
            'process_id' => getmypid(),
            'total_episodes' => 1,
            'source_metadata' => ['original_language' => 'ar'],
        ]);
        $item = $import->items()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'status' => 'queued',
        ]);

        app()->call([new ImportFilmohubSeries($import->id), 'handle']);

        $item->refresh();
        $this->assertSame('failed', $item->status);
        $this->assertStringContainsString('HTTP error 503', $item->error);
        $this->assertStringNotContainsString('private-token', $item->error);
        Notification::assertNothingSent();
    }

    public static function subtitleCases(): array
    {
        return [
            'non-Arabic source downloads a matching Arabic subtitle' => ['en', 'attached', 'arabic-subtitle'],
            'non-Arabic source schedules one cached-search recheck after a no-match' => ['en', 'no_match', null],
            'Arabic audio still searches for an Arabic subtitle' => ['ar', 'attached', 'arabic-subtitle'],
            'one failed recipient does not block the rest or mark all emails sent' => ['ar', 'attached', 'arabic-subtitle', true],
        ];
    }

    /**
     * @return array{import: SeriesImport, items: list<SeriesImportItem>, episodes: list<Episode>}
     */
    private function completedSubtitleEpisodes(User $user, int $episodeCount = 2): array
    {
        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
            'season_count' => max(1, (int) ceil($episodeCount / 3)),
        ]);
        $import = SeriesImport::factory()->create([
            'user_id' => $user->id,
            'series_id' => $series->id,
            'title' => 'Sherlock',
            'source_url' => 'https://www.filmohub.com/foreign/tv/sherlock',
            'status' => 'complete',
            'phase' => 'Complete',
            'completed_episodes' => $episodeCount,
            'total_episodes' => $episodeCount,
            'progress_percent' => 100,
            'source_metadata' => [
                'year' => 2010,
                'imdb_id' => 'tt1475582',
                'original_language' => 'en',
                'new_series_notification_sent_at' => now()->toIso8601String(),
            ],
        ]);
        $items = [];
        $episodes = [];
        for ($index = 0; $index < $episodeCount; $index++) {
            $seasonNumber = intdiv($index, 3) + 1;
            $episodeNumber = ($index % 3) + 1;
            $subtitleStatus = $index % 2 === 0 ? 'unavailable' : 'not_configured';
            $diskPath = sprintf('series/sherlock/Season %02d/Sherlock.S%02dE%02d.720p.Filmohub.mp4', $seasonNumber, $seasonNumber, $episodeNumber);
            Storage::disk('local')->put($diskPath, 'existing-video-'.$episodeNumber);
            $episodes[] = $series->episodes()->create([
                'season_number' => $seasonNumber,
                'episode_number' => $episodeNumber,
                'title' => 'Episode '.$episodeNumber,
                'filename' => basename($diskPath),
                'disk_path' => $diskPath,
                'is_available' => true,
            ]);
            $items[] = $import->items()->create([
                'season_number' => $seasonNumber,
                'episode_number' => $episodeNumber,
                'title' => 'Episode '.$episodeNumber,
                'status' => 'complete',
                'phase' => 'Complete',
                'progress_percent' => 100,
                'subtitle_status' => $subtitleStatus,
                'source_metadata' => [
                    'selected_quality' => '720p',
                    'selected_filename' => basename($diskPath),
                ],
            ]);
        }

        return ['import' => $import, 'items' => $items, 'episodes' => $episodes];
    }

    private function seriesSearchEvent(): string
    {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode([
                'title' => [
                    'title' => 'Sherlock',
                    'mediaType' => 'tv',
                    'releaseYear' => 2010,
                    'originalLanguage' => 'en',
                    'tmdbId' => 19885,
                    'overview' => 'A consulting detective solves crimes.',
                    'genres' => ['Crime', 'Drama'],
                ],
                'source' => 'catalog',
            ], JSON_THROW_ON_ERROR).PHP_EOL
            .PHP_EOL.'event: done'.PHP_EOL.PHP_EOL;
    }

    private function seriesSearchEventWithTwoResults(): string
    {
        $events = '';
        foreach (['sherlock-no-download', 'sherlock-download'] as $slug) {
            $events .= 'event: result'.PHP_EOL
                .'data: '.json_encode([
                    'title' => [
                        'title' => 'Sherlock',
                        'slug' => $slug,
                        'mediaType' => 'tv',
                        'releaseYear' => 2010,
                        'originalLanguage' => 'en',
                        'tmdbId' => 19885,
                        'overview' => 'A consulting detective solves crimes.',
                        'genres' => ['Crime', 'Drama'],
                    ],
                    'source' => 'catalog',
                ], JSON_THROW_ON_ERROR).PHP_EOL
                .PHP_EOL;
        }

        return $events.'event: done'.PHP_EOL.PHP_EOL;
    }

    private function seriesMetadataEvent(string $description): string
    {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode([
                'title' => [
                    'title' => 'Sherlock',
                    'mediaType' => 'tv',
                    'releaseYear' => 2010,
                    'originalLanguage' => 'en',
                    'tmdbId' => 19885,
                    'overview' => $description,
                    'posterUrl' => '/api/img?p=sherlock',
                    'genres' => ['Crime', 'Drama'],
                ],
                'source' => 'catalog',
            ], JSON_THROW_ON_ERROR).PHP_EOL
            .PHP_EOL.'event: done'.PHP_EOL.PHP_EOL;
    }

    private function seriesPage(): string
    {
        $seasonEpisodes = json_encode([
            [
                'label' => '720p · Persian Subtitles',
                'url' => 'https://s3.dlofwar.top/series/Sherlock.S02E01.720p.BluRay.SoftSub.mkv',
                'season' => 2,
                'episode' => 1,
            ],
            [
                'label' => '720p · Persian Subtitles',
                'url' => 'https://s4.avadl.top/series/Sherlock.S02E02.720p.BluRay.ShAaNiG.mkv',
                'season' => 2,
                'episode' => 2,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $flightPayload = json_encode([1, $seasonEpisodes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return '<html><body><h1>Sherlock</h1>'
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv')
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E02.720p.BluRay.SoftSub.mkv')
            .'<script>self.__next_f.push('.$flightPayload.');</script></body></html>';
    }

    private function oneEpisodePage(string $mediaUrl): string
    {
        return '<html><body><h1>Sherlock</h1>'.$this->downloadLink($mediaUrl).'</body></html>';
    }

    private function downloadLink(string $mediaUrl): string
    {
        return '<a href="/api/cdn/go?url='.rawurlencode($mediaUrl).'">download</a>';
    }
}
