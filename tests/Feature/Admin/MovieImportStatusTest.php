<?php

namespace Tests\Feature\Admin;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\MovieSourceTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MovieImportStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_aflaam_retry_queues_oracle_resolution_instead_of_running_a_local_scraper(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = $this->failedImport($admin);

        $this->actingAs($admin)->postJson(route('admin.library.movies.imports.start', $import))
            ->assertAccepted()->assertJsonPath('status', 'resolving');

        $task = MovieSourceTask::query()->where('operation', 'resolve')->firstOrFail();
        $this->assertSame($import->id, $task->request_payload['existing_import_id']);
        $this->assertSame('https://aflaam.com/movie/920/joker', $task->request_payload['source_url']);
        $this->assertSame('starting', $import->fresh()->status);
    }

    public function test_import_job_does_not_scrape_and_does_not_publish_when_ffprobe_fails(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        Process::fake(fn () => Process::result(errorOutput: 'Probe failed.', exitCode: 1));
        Http::fake(['af2.dl365s.com/*' => Http::response('', 206, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="Joker.mp4"',
            'Content-Range' => 'bytes 0-0/20000000',
            'Content-Length' => '1',
            'Accept-Ranges' => 'bytes',
        ])]);
        config(['movie_imports.authorized_media_hosts' => ['af2.dl365s.com']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Joker (2019)',
            'source' => 'Aflaam',
            'source_url' => 'https://aflaam.com/movie/920/joker',
            'status' => 'queued',
            'source_metadata' => ['year' => '2019', 'selected_quality' => '720p'],
        ]);
        $variant = [
            'quality' => '720p',
            'server' => 'af2.dl365s.com',
            'filename' => 'Joker.2019.720p.BluRay.aflaam.com.mp4',
            'url' => 'https://af2.dl365s.com/joker.mp4?fresh=1',
            'referer' => 'https://aflaam.com/download/6120/920/joker',
            'user_agent' => 'Oracle Chrome Test Agent',
            'cookie' => 'aflaam-session=scoped',
            'cookie_host' => 'af2.dl365s.com',
            'supports_range' => true,
        ];

        app()->call([new ImportMovie($import->id, false, $variant), 'handle']);

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertDatabaseCount('movies', 0);
        Process::assertRan(fn ($process): bool => in_array($variant['url'], $process->command, true)
            && in_array("Referer: {$variant['referer']}\r\nUser-Agent: {$variant['user_agent']}\r\nCookie: {$variant['cookie']}\r\n", $process->command, true));
    }

    public function test_missing_fresh_oracle_media_payload_fails_without_provider_resolution(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Old Film',
            'source' => 'Aflaam',
            'source_url' => 'https://aflaam.com/movie/920/joker',
            'status' => 'queued',
        ]);

        app()->call([new ImportMovie($import->id), 'handle']);

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertStringContainsString('Oracle did not provide a validated fresh Aflaam media response', $import->fresh()->error);
    }

    public function test_legacy_import_cannot_be_restarted_through_the_aflaam_resolver(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Old Film',
            'source' => 'Legacy',
            'source_url' => 'https://example.com/film',
            'status' => 'failed',
        ]);

        $this->actingAs($admin)->postJson(route('admin.library.movies.imports.start', $import))->assertStatus(410);
        $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk()->assertJsonPath('imports.0.can_start', false);
    }

    private function failedImport(User $user): MovieImport
    {
        return MovieImport::query()->create([
            'user_id' => $user->id,
            'title' => 'Joker (2019)',
            'source' => 'Aflaam',
            'source_url' => 'https://aflaam.com/movie/920/joker',
            'status' => 'failed',
            'idempotency_key' => 'joker-retry-2019-0001',
            'source_metadata' => ['external_id' => '920', 'year' => '2019', 'selected_quality' => '720p'],
        ]);
    }
}
