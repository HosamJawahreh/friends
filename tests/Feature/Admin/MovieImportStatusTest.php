<?php

namespace Tests\Feature\Admin;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MovieImportStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_can_read_import_progress_without_source_urls(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Example Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/example-film',
            'status' => 'running',
            'phase' => 'Downloading',
            'progress_percent' => 42,
            'downloaded_bytes' => 450000000,
        ]);

        $this->actingAs($member)->get(route('admin.library.movies.imports.status'))->assertForbidden();
        $response = $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'));

        $response->assertOk()
            ->assertJsonPath('imports.0.id', $import->id)
            ->assertJsonPath('imports.0.progress_percent', 42)
            ->assertJsonPath('imports.0.downloaded_bytes', 450000000)
            ->assertJsonPath('imports.0.phase', 'Downloading')
            ->assertDontSee('archive.org/details');
    }

    public function test_status_keeps_all_active_imports_visible_after_more_than_ten_newer_imports(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $activeImport = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Older Running Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/older-running-film',
            'status' => 'running',
        ]);
        MovieImport::query()->whereKey($activeImport->id)->update(['created_at' => now()->subDay()]);

        foreach (range(1, 11) as $number) {
            MovieImport::query()->create([
                'user_id' => $admin->id,
                'title' => "Completed Film {$number}",
                'source' => 'Internet Archive',
                'source_url' => "https://archive.org/details/completed-film-{$number}",
                'status' => 'complete',
            ]);
        }

        $this->actingAs($admin)
            ->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $activeImport->id,
                'status' => 'running',
            ])
            ->assertDontSee('Completed Film');
    }

    public function test_completed_imports_are_hidden_from_status_and_recent_downloads(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Finished Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/finished-film',
            'status' => 'complete',
            'progress_percent' => 100,
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()
            ->assertJsonPath('imports', []);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertDontSee('Recent downloads')
            ->assertDontSee('Finished Film');
    }

    public function test_admin_can_start_a_waiting_import_without_changing_completed_jobs(): void
    {
        Queue::fake();
        Bus::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id, 'title' => 'Waiting Film', 'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/waiting-film', 'status' => 'queued',
        ]);
        $import->forceFill(['created_at' => now()->subMinutes(10)])->save();

        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()
            ->assertJsonPath('imports.0.can_start', true)
            ->assertJsonPath('imports.0.start_warning', null);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))->assertRedirect();
        }

        $this->assertDatabaseHas('movie_imports', ['id' => $import->id, 'status' => 'starting']);
        Bus::assertDispatchedSyncTimes(ImportMovie::class, 1);
        Queue::assertNothingPushed();

        $import->update(['status' => 'complete']);
        $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))->assertRedirect();

        Bus::assertDispatchedSyncTimes(ImportMovie::class, 1);
        Queue::assertNothingPushed();
    }

    public function test_stale_starting_import_can_be_restarted_synchronously(): void
    {
        Queue::fake();
        Bus::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Stalled Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/stalled-film',
            'status' => 'starting',
            'phase' => 'Starting direct download',
        ]);
        MovieImport::query()->whereKey($import->getKey())->update(['updated_at' => now()->subMinutes(3)]);

        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()
            ->assertJsonPath('imports.0.can_start', true)
            ->assertJsonPath('imports.0.start_warning', 'The direct download request did not start. Try again.');

        $this->actingAs($admin)
            ->post(route('admin.library.movies.imports.start', $import))
            ->assertRedirect(route('admin.library.movies.create'));

        Bus::assertDispatchedSyncTimes(ImportMovie::class, 1);
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('movie_imports', ['id' => $import->id, 'status' => 'starting']);
    }

    public function test_failed_download_can_be_retried_and_clears_previous_error(): void
    {
        Queue::fake();
        Bus::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Failed Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/failed-film',
            'status' => 'failed',
            'phase' => 'Failed',
            'error' => 'Source movie duration could not be verified.',
        ]);

        $this->actingAs($admin)->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee('Download failed')
            ->assertSee('Retry download')
            ->assertSee('Remove failed import');
        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()
            ->assertJsonPath('imports.0.can_start', true);
        $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))
            ->assertRedirect(route('admin.library.movies.create'));

        $this->assertDatabaseHas('movie_imports', [
            'id' => $import->id,
            'status' => 'starting',
            'phase' => 'Starting direct download',
            'progress_percent' => 0,
            'downloaded_bytes' => 0,
            'error' => null,
        ]);
        Bus::assertDispatchedSyncTimes(ImportMovie::class, 1);
        Queue::assertNothingPushed();
    }

    public function test_stale_start_button_is_already_rendered_for_status_polling_to_reveal(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Stalled Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/stalled-film',
            'status' => 'starting',
            'phase' => 'Starting direct download',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.library.movies.create'));

        $response->assertOk()
            ->assertSee('data-import-start-form', false)
            ->assertSee('data-import-poll-error', false);
        $this->assertMatchesRegularExpression('/<form[^>]*data-import-start-form[^>]*\shidden(?:\s|>)/', $response->getContent());

        $import->timestamps = false;
        $import->forceFill(['updated_at' => now()->subMinutes(3)])->save();
        $this->assertTrue($import->fresh()->updated_at->lt(now()->subMinutes(2)));

        $staleResponse = $this->get(route('admin.library.movies.create'));

        $staleResponse->assertOk()->assertSee('The direct download request did not start.', false);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*data-import-start-form[^>]*\shidden(?:\s|>)/', $staleResponse->getContent());
    }

    public function test_non_admin_cannot_start_a_waiting_import(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id, 'title' => 'Waiting Film', 'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/waiting-film', 'status' => 'queued',
        ]);

        $this->actingAs($member)->post(route('admin.library.movies.imports.start', $import))->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_admin_can_start_multiple_downloads_without_affecting_an_active_import(): void
    {
        Queue::fake();
        Bus::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $activeImport = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Active Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/active-film',
            'status' => 'running',
        ]);
        $imports = collect(range(1, 3))->map(fn (int $number): MovieImport => MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => "Waiting Film {$number}",
            'source' => 'Internet Archive',
            'source_url' => "https://archive.org/details/waiting-film-{$number}",
            'status' => 'queued',
        ]));

        foreach ($imports as $import) {
            $this->actingAs($admin)
                ->postJson(route('admin.library.movies.imports.start', $import))
                ->assertOk()
                ->assertJsonPath('status', 'starting');
        }

        $this->assertDatabaseHas('movie_imports', ['id' => $activeImport->id, 'status' => 'running']);
        foreach ($imports as $import) {
            $this->assertDatabaseHas('movie_imports', ['id' => $import->id, 'status' => 'starting']);
        }
        Bus::assertDispatchedSyncTimes(ImportMovie::class, 3);
        Queue::assertNothingPushed();
    }

    public function test_admin_can_cancel_a_queued_import_and_delete_its_record(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id, 'title' => 'Waiting Film', 'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/waiting-film', 'status' => 'queued',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.library.movies.imports.destroy', $import))
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHas('status', 'Import cancelled and removed.');

        $this->assertDatabaseMissing('movie_imports', ['id' => $import->id]);
    }

    public function test_admin_can_remove_a_failed_import(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Failed Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/failed-film',
            'status' => 'failed',
            'error' => 'The source stream was unavailable.',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.library.movies.imports.destroy', $import))
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHas('status', 'Failed import removed.');

        $this->assertDatabaseMissing('movie_imports', ['id' => $import->id]);
    }

    public function test_admin_can_cancel_a_running_import_and_delete_its_record(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id, 'title' => 'Running Film', 'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/running-film', 'status' => 'running',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.library.movies.imports.destroy', $import))
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHas('status', 'Import cancelled and removed.');

        $this->assertDatabaseMissing('movie_imports', ['id' => $import->id]);
    }

    public function test_admin_can_cancel_a_starting_import_and_delete_its_record(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id, 'title' => 'Starting Film', 'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/starting-film', 'status' => 'starting',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.library.movies.imports.destroy', $import))
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHas('status', 'Import cancelled and removed.');

        $this->assertDatabaseMissing('movie_imports', ['id' => $import->id]);
    }

    public function test_admin_cannot_cancel_an_import_that_is_already_publishing(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id, 'title' => 'Publishing Film', 'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/publishing-film', 'status' => 'publishing',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.library.movies.imports.destroy', $import))
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHasErrors('import');

        $this->assertDatabaseHas('movie_imports', ['id' => $import->id, 'status' => 'publishing']);
    }

    public function test_non_admin_cannot_cancel_a_movie_import(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id, 'title' => 'Waiting Film', 'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/waiting-film', 'status' => 'queued',
        ]);

        $this->actingAs($member)
            ->delete(route('admin.library.movies.imports.destroy', $import))
            ->assertForbidden();

        $this->assertDatabaseHas('movie_imports', ['id' => $import->id, 'status' => 'queued']);
    }
}
