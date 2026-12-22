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
            ->assertOk()->assertJsonPath('imports.0.worker_warning', 'Import worker has not started. Start it below or check the server scheduler.');

        $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))->assertRedirect();
        $import->update(['status' => 'complete']);
        $this->actingAs($admin)->post(route('admin.library.movies.imports.start', $import))->assertRedirect();

        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->connection === 'background');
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
}
