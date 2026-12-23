<?php

namespace Tests\Feature\Admin;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MovieImportStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_retired_remote_import_cannot_be_restarted(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Old Film',
            'source' => 'Legacy',
            'source_url' => 'https://example.com/film',
            'status' => 'failed',
        ]);

        $this->actingAs($admin)->postJson(route('admin.library.movies.imports.start', $import))
            ->assertStatus(410);
        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()->assertJsonPath('imports.0.can_start', false);
        $this->actingAs($admin)->get(route('admin.library.movies.create'))
            ->assertOk()->assertDontSee('Retry download');
    }

    public function test_queued_legacy_job_marks_import_failed_without_provider_invocation(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Old Film',
            'source' => 'Legacy',
            'source_url' => 'https://example.com/film',
            'status' => 'queued',
        ]);

        app()->call([new ImportMovie($import->id), 'handle']);

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_approved_media_is_not_published_when_file_verification_fails(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        Process::fake(fn () => Process::result(errorOutput: 'Probe failed.', exitCode: 1));
        config(['movie_imports.authorized_media_hosts' => ['media.example']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Joker (2019)',
            'source' => 'Authorized Media',
            'source_url' => 'https://media.example/joker.mp4',
            'status' => 'queued',
            'source_metadata' => ['year' => '2019', 'director' => ['Todd Phillips']],
        ]);

        app()->call([new ImportMovie($import->id), 'handle']);

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertDatabaseCount('movies', 0);
        Process::assertRan(fn ($process): bool => in_array('https://media.example/joker.mp4', $process->command, true));
    }
}
