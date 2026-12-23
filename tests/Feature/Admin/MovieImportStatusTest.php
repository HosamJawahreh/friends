<?php

namespace Tests\Feature\Admin;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\MovieSourceBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MovieImportStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_retired_remote_import_cannot_be_restarted(): void
    {
        config(['movie_imports.cdp_url' => 'http://127.0.0.1:9222']);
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
        config(['movie_imports.authorized_media_hosts' => ['cdn-video.xyz']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Joker (2019)',
            'source' => 'TopCinema',
            'source_url' => 'https://web6.topcinema.fan/joker/',
            'status' => 'queued',
            'source_metadata' => ['year' => '2019', 'director' => ['Todd Phillips']],
        ]);
        $this->mock(MovieSourceBrowser::class)->shouldReceive('run')->once()
            ->with('resolve', 'https://web6.topcinema.fan/joker/', 'TopCinema')
            ->andReturn(['variants' => [[
                'quality' => '720p', 'url' => 'https://serv-stream.cdn-video.xyz/joker.mp4?token=short',
                'referer' => 'https://down.vidtube.one/d/joker',
                'user_agent' => 'Oracle Chrome Test Agent', 'cookie' => 'session=temporary',
            ]]]);

        app()->call([new ImportMovie($import->id), 'handle']);

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertDatabaseCount('movies', 0);
        Process::assertRan(fn ($process): bool => in_array('https://serv-stream.cdn-video.xyz/joker.mp4?token=short', $process->command, true)
            && in_array("Referer: https://down.vidtube.one/d/joker\r\nUser-Agent: Oracle Chrome Test Agent\r\nCookie: session=temporary\r\n", $process->command, true));
    }
}
