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
            ->assertJsonPath('imports.0.worker_warning', 'Import worker has not started. Start it below or check the server scheduler.');

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))->assertRedirect();
        }

        $this->assertDatabaseHas('movie_imports', ['id' => $import->id, 'status' => 'starting']);
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->connection === 'background');
        Queue::assertPushedTimes(ImportMovie::class, 1);

        $import->update(['status' => 'complete']);
        $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))->assertRedirect();

        Queue::assertPushedTimes(ImportMovie::class, 1);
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
