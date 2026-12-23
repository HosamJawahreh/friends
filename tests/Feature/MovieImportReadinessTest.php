<?php

namespace Tests\Feature;

use App\Support\MovieImportReadiness;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class MovieImportReadinessTest extends TestCase
{
    public function test_readiness_checks_only_interserver_ffmpeg_and_ffprobe(): void
    {
        $finder = $this->mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->once()->with('ffmpeg')->andReturn(PHP_BINARY);
        $finder->shouldReceive('find')->once()->with('ffprobe')->andReturn('/missing/ffprobe');
        Process::fake(fn ($process) => Process::result(exitCode: $process->command[0] === PHP_BINARY ? 0 : 1));

        $result = (new MovieImportReadiness($finder))->check();

        $this->assertSame('Oracle Aflaam worker', $result['browser_mode']);
        $this->assertSame([
            'FFprobe executable is unavailable to PHP. Set FFPROBE_BINARY to its full server path.',
        ], $result['missing']);
    }

    public function test_configured_ffmpeg_paths_are_used_without_checking_node_or_chromium(): void
    {
        config([
            'services.ffmpeg_binary' => PHP_BINARY,
            'services.ffprobe_binary' => PHP_BINARY,
        ]);
        $finder = $this->mock(ExecutableFinder::class);
        $finder->shouldNotReceive('find');
        Process::fake(fn () => Process::result(exitCode: 0));

        $result = (new MovieImportReadiness($finder))->check();

        $this->assertSame([], $result['missing']);
        $this->assertSame('Oracle Aflaam worker', $result['browser_mode']);
    }
}
