<?php

namespace Tests\Feature;

use App\Support\MovieImportReadiness;
use App\Support\MovieSourceBrowser;
use Illuminate\Support\Facades\Process;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class MovieImportReadinessTest extends TestCase
{
    public function test_remote_cdp_is_recognized_and_failed_ffprobe_is_reported(): void
    {
        config(['movie_imports.cdp_url' => 'http://127.0.0.1:9222']);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('nodeExecutablePath')->once()->andReturn('/usr/bin/node');
        $browser->shouldReceive('runtimeEnvironment')->once()->andReturn([]);
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->once()->with('ffmpeg')->andReturn('/usr/bin/ffmpeg');
        $finder->shouldReceive('find')->once()->with('ffprobe')->andReturn('/usr/bin/ffprobe');
        Process::fake(fn ($process) => Process::result(exitCode: $process->command[0] === '/usr/bin/ffprobe' ? 1 : 0));

        $readiness = new MovieImportReadiness($browser, $finder);
        $result = $readiness->check();

        $this->assertSame('Remote Chromium CDP configured', $result['browser_mode']);
        $this->assertSame([
            'FFprobe executable is unavailable to PHP. Set FFPROBE_BINARY to its full server path.',
        ], $result['missing']);
    }

    public function test_configured_ffmpeg_paths_are_used_even_when_not_found_on_path(): void
    {
        config([
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
            'services.ffmpeg_binary' => PHP_BINARY,
            'services.ffprobe_binary' => PHP_BINARY,
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('nodeExecutablePath')->once()->andReturn(PHP_BINARY);
        $browser->shouldReceive('runtimeEnvironment')->once()->andReturn([]);
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldNotReceive('find');
        Process::fake(fn () => Process::result(exitCode: 0));

        $result = (new MovieImportReadiness($browser, $finder))->check();

        $this->assertFalse(collect($result['missing'])->contains(fn (string $message): bool => str_contains($message, 'FFmpeg')));
        $this->assertFalse(collect($result['missing'])->contains(fn (string $message): bool => str_contains($message, 'FFprobe')));
    }
}
