<?php

namespace Tests\Feature\Admin;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\MovieSourceBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
        Http::fake(['serv-stream.cdn-video.xyz/*' => Http::response('', 206, [
            'Content-Type' => 'video/mp4',
            'Content-Range' => 'bytes 0-0/20000000',
            'Content-Length' => '1',
            'Accept-Ranges' => 'bytes',
        ])]);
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
                'cookie_host' => 'serv-stream.cdn-video.xyz',
            ]]]);

        app()->call([new ImportMovie($import->id), 'handle']);

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertDatabaseCount('movies', 0);
        Process::assertRan(fn ($process): bool => in_array('https://serv-stream.cdn-video.xyz/joker.mp4?token=short', $process->command, true)
            && in_array("Referer: https://down.vidtube.one/d/joker\r\nUser-Agent: Oracle Chrome Test Agent\r\nCookie: session=temporary\r\n", $process->command, true));
    }

    public function test_import_attempts_providers_in_priority_order_until_file_verification_fails_or_succeeds(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        Process::fake(fn () => Process::result(errorOutput: 'Source unavailable.', exitCode: 1));
        Http::fake(['cdn-video.xyz/*' => Http::response('', 206, [
            'Content-Type' => 'video/mp4',
            'Content-Range' => 'bytes 0-0/20000000',
            'Content-Length' => '1',
            'Accept-Ranges' => 'bytes',
        ])]);
        Log::spy();
        config(['movie_imports.authorized_media_hosts' => ['cdn-video.xyz']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $sources = [
            'Aflaam' => 'https://aflaam.com/movie/920/joker',
            'MyCima' => 'https://mycima.fly/movie/joker-2019',
            'TopCinema' => 'https://web6.topcinema.fan/joker-2019/',
        ];
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Joker (2019)',
            'source' => 'Aflaam',
            'source_url' => $sources['Aflaam'],
            'status' => 'queued',
            'source_metadata' => ['sources' => $sources, 'selected_quality' => '720p'],
        ]);
        $browser = $this->mock(MovieSourceBrowser::class);
        foreach ($sources as $provider => $sourceUrl) {
            $browser->shouldReceive('run')->once()->with('resolve', $sourceUrl, $provider)->andReturn([
                'variants' => [[
                    'quality' => $provider === 'MyCima' ? '1080p' : '720p',
                    'server' => 'cdn-video.xyz',
                    'filename' => strtolower($provider).'-joker.mp4',
                    'url' => 'https://cdn-video.xyz/'.strtolower($provider).'.mp4',
                    'referer' => $sourceUrl,
                ]],
            ]);
        }

        app()->call([new ImportMovie($import->id), 'handle']);

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertSame('TopCinema', $import->fresh()->source);
        $this->assertSame('720p', $import->fresh()->source_metadata['selected_quality']);
        $this->assertSame('topcinema-joker.mp4', $import->fresh()->source_metadata['selected_filename']);
        Log::shouldHaveReceived('notice')->times(3)->withArgs(fn (string $message, array $context): bool => $message === 'Movie provider file failed verification; trying the next provider.'
            && in_array($context['provider'] ?? null, ['Aflaam', 'MyCima', 'TopCinema'], true)
        );
    }
}
