<?php

namespace Tests\Feature\Admin;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_admin_can_start_a_waiting_import_without_changing_completed_jobs(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id, 'title' => 'Waiting Film', 'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/waiting-film', 'status' => 'queued',
        ]);
        $import->forceFill(['created_at' => now()->subMinutes(10)])->save();

        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()
            ->assertJsonPath('imports.0.can_start', true)
            ->assertJsonPath('imports.0.worker_warning', 'No worker has claimed this import. Check that the scheduled movie-import queue worker is running, then try again.');

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))->assertRedirect();
        }

        $this->assertDatabaseHas('movie_imports', ['id' => $import->id, 'status' => 'starting']);
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->connection === 'background');
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->connection === 'movie_imports' && $job->queue === 'movie-imports');
        Queue::assertPushedTimes(ImportMovie::class, 2);

        $import->update(['status' => 'complete']);
        $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))->assertRedirect();

        Queue::assertPushedTimes(ImportMovie::class, 2);
    }

    public function test_stale_starting_import_can_be_restarted_through_both_queue_paths(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Stalled Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/stalled-film',
            'status' => 'starting',
            'phase' => 'Waiting for worker',
        ]);
        MovieImport::query()->whereKey($import->getKey())->update(['updated_at' => now()->subMinutes(3)]);

        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()
            ->assertJsonPath('imports.0.can_start', true)
            ->assertJsonPath('imports.0.worker_warning', 'No worker has claimed this import. Check that the scheduled movie-import queue worker is running, then try again.');

        $this->actingAs($admin)
            ->post(route('admin.library.movies.imports.start', $import))
            ->assertRedirect(route('admin.library.movies.create'));

        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->connection === 'movie_imports' && $job->queue === 'movie-imports');
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->connection === 'background');
        Queue::assertPushedTimes(ImportMovie::class, 2);
        $this->assertDatabaseHas('movie_imports', ['id' => $import->id, 'status' => 'starting']);
    }

    public function test_failed_download_can_be_retried_and_clears_previous_error(): void
    {
        Queue::fake();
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
            ->assertSee('Retry download');
        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()
            ->assertJsonPath('imports.0.can_start', true);
        $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))
            ->assertRedirect(route('admin.library.movies.create'));

        $this->assertDatabaseHas('movie_imports', [
            'id' => $import->id,
            'status' => 'starting',
            'phase' => 'Waiting for worker',
            'progress_percent' => 0,
            'downloaded_bytes' => 0,
            'error' => null,
        ]);
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->connection === 'movie_imports' && $job->queue === 'movie-imports');
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->connection === 'background');
        Queue::assertPushedTimes(ImportMovie::class, 2);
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
            'phase' => 'Waiting for worker',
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

        $staleResponse->assertOk()->assertSee('No worker has claimed this import.', false);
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
