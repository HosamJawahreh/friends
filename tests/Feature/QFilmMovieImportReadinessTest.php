<?php

namespace Tests\Feature;

use App\Support\MovieImportReadiness;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class QFilmMovieImportReadinessTest extends TestCase
{
    public function test_direct_php_process_and_media_binaries_are_reported_ready(): void
    {
        config([
            'movie_imports.php_binary' => PHP_BINARY,
            'movie_imports.setsid_binary' => '/usr/bin/setsid',
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => '/etc/pki/ca-trust/extracted/pem/tls-ca-bundle.pem',
        ]);

        $readiness = app(MovieImportReadiness::class)->check();

        $this->assertSame([], $readiness['missing']);
        $this->assertSame('QFilm direct HTTP', $readiness['browser_mode']);
    }

    public function test_unusable_php_cli_is_reported_before_a_movie_import_is_started(): void
    {
        config([
            'movie_imports.php_binary' => '/usr/local/php83/bin/php',
            'movie_imports.setsid_binary' => '/usr/bin/setsid',
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => null,
        ]);

        $readiness = app(MovieImportReadiness::class)->check();

        $this->assertContains(
            'A working PHP CLI is unavailable to the web process. Set MOVIE_IMPORT_PHP_BINARY to its full server path.',
            $readiness['missing'],
        );
    }

    public function test_external_cli_and_ca_paths_are_not_probed_from_the_web_process(): void
    {
        config([
            'movie_imports.php_binary' => '/usr/local/php83/bin/php',
            'movie_imports.setsid_binary' => '/usr/bin/setsid',
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => '/etc/pki/ca-trust/extracted/pem/tls-ca-bundle.pem',
        ]);
        Process::fake(fn ($process) => Process::result(
            output: ($process->command[1] ?? null) === '-r' ? 'cli' : '',
        ));

        $readiness = app(MovieImportReadiness::class)->check();

        $this->assertSame([], $readiness['missing']);
    }

    public function test_process_proof_command_reports_both_lifecycle_markers(): void
    {
        $this->artisan('friends:process-proof', ['seconds' => 1])
            ->expectsOutputToContain('PROCESS_STARTED pid=')
            ->expectsOutputToContain('PROCESS_FINISHED pid=')
            ->assertExitCode(0);
    }
}
