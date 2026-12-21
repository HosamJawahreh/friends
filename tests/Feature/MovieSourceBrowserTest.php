<?php

namespace Tests\Feature;

use App\Support\MovieSourceBrowser;
use Illuminate\Support\Facades\Process;
use Mockery;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class MovieSourceBrowserTest extends TestCase
{
    public function test_configured_absolute_node_path_is_invoked_without_executable_stat(): void
    {
        $nodePath = '/opt/alt/alt-nodejs22/root/usr/bin/node';
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldNotReceive('find');
        $this->app->instance(ExecutableFinder::class, $finder);

        config([
            'movie_imports.node' => $nodePath,
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
        ]);
        Process::preventStrayProcesses();
        Process::fake([
            '*' => Process::result(output: '{"results":[]}'),
        ]);

        $results = app(MovieSourceBrowser::class)->run('search', 'Example Movie');

        $this->assertSame(['results' => []], $results);
        Process::assertRan([$nodePath, base_path('scripts/movie-source.mjs'), 'search', 'Example Movie']);
    }

    public function test_configured_headless_shell_and_library_path_reach_node_without_changing_arguments(): void
    {
        $nodePath = '/opt/alt/alt-nodejs22/root/usr/bin/node';
        $headlessShellPath = '/home/brandmak/.cache/ms-playwright/chromium_headless_shell-1208/chrome-headless-shell-linux64/chrome-headless-shell';
        $libraryPath = '/home/brandmak/gbm-test/extracted/usr/lib64';
        $cdpUrl = 'http://127.0.0.1:9222';
        $inheritedLibraryPath = '/opt/alt/node/lib:/usr/lib64';
        $originalLibraryPath = getenv('LD_LIBRARY_PATH');
        putenv('LD_LIBRARY_PATH='.$inheritedLibraryPath);

        config([
            'movie_imports.node' => $nodePath,
            'movie_imports.chrome' => $headlessShellPath,
            'movie_imports.cdp_url' => $cdpUrl,
            'movie_imports.ld_library_path' => $libraryPath,
        ]);
        Process::preventStrayProcesses();
        Process::fake([
            '*' => Process::result(output: '{"results":[]}'),
        ]);

        try {
            $results = app(MovieSourceBrowser::class)->run('search', 'Example Movie');

            $this->assertSame(['results' => []], $results);
            Process::assertRan(fn ($process): bool => $process->command === [
                $nodePath,
                base_path('scripts/movie-source.mjs'),
                'search',
                'Example Movie',
            ] && ($process->environment['MOVIE_SOURCE_CHROME'] ?? null) === $headlessShellPath
                && ($process->environment['MOVIE_SOURCE_CDP_URL'] ?? null) === $cdpUrl
                && ($process->environment['LD_LIBRARY_PATH'] ?? null) === $libraryPath.PATH_SEPARATOR.$inheritedLibraryPath
                && ! array_key_exists('PATH', $process->environment));
        } finally {
            if ($originalLibraryPath === false) {
                putenv('LD_LIBRARY_PATH');
            } else {
                putenv('LD_LIBRARY_PATH='.$originalLibraryPath);
            }
        }
    }

    public function test_process_environment_additions_preserve_existing_environment_variables(): void
    {
        $existingPath = getenv('PATH');

        $result = Process::env([
            'FRIENDS_MOVIE_IMPORT_ADDITIONAL' => 'configured',
        ])->run([
            PHP_BINARY,
            '-r',
            'echo getenv("PATH")."|".getenv("FRIENDS_MOVIE_IMPORT_ADDITIONAL");',
        ]);

        $this->assertSame(0, $result->exitCode());
        $this->assertSame($existingPath.'|configured', trim($result->output()));
    }

    public function test_node_process_failure_is_reported(): void
    {
        $nodePath = '/opt/alt/alt-nodejs22/root/usr/bin/node';
        $chromePath = '/home/brandmak/.cache/ms-playwright/chromium_headless_shell-1208/chrome-headless-shell-linux64/chrome-headless-shell';
        $libraryPath = '/home/brandmak/gbm-test/extracted/usr/lib64';
        $cdpUrl = 'wss://browser.example/session?token=sensitive-token';
        $scriptPath = base_path('scripts/movie-source.mjs');

        config([
            'movie_imports.node' => $nodePath,
            'movie_imports.chrome' => $chromePath,
            'movie_imports.cdp_url' => $cdpUrl,
            'movie_imports.ld_library_path' => $libraryPath,
        ]);
        Process::preventStrayProcesses();
        Process::fake([
            '*' => Process::result(
                errorOutput: implode(' ', [$nodePath, $chromePath, $libraryPath, $cdpUrl, $scriptPath]),
                exitCode: 127,
            ),
        ]);

        try {
            app(MovieSourceBrowser::class)->run('search', 'Example Movie');
            $this->fail('A failed Node process must produce a diagnostic.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Movie browser exited with code 127:', $exception->getMessage());
            foreach ([$nodePath, $chromePath, $libraryPath, $cdpUrl, $scriptPath] as $sensitiveValue) {
                $this->assertStringNotContainsString($sensitiveValue, $exception->getMessage());
            }
        }

    }

    public function test_node_start_failure_is_reported(): void
    {
        $nodePath = '/opt/alt/alt-nodejs22/root/usr/bin/node';
        $chromePath = '/home/brandmak/.cache/ms-playwright/chromium_headless_shell-1208/chrome-headless-shell-linux64/chrome-headless-shell';
        $libraryPath = '/home/brandmak/gbm-test/extracted/usr/lib64';
        $cdpUrl = 'wss://browser.example/session?token=sensitive-token';
        $scriptPath = base_path('scripts/movie-source.mjs');

        config([
            'movie_imports.node' => $nodePath,
            'movie_imports.chrome' => $chromePath,
            'movie_imports.cdp_url' => $cdpUrl,
            'movie_imports.ld_library_path' => $libraryPath,
        ]);
        Process::preventStrayProcesses();
        Process::fake([
            '*' => fn () => throw new RuntimeException(implode(' ', [$nodePath, $chromePath, $libraryPath, $cdpUrl, $scriptPath])),
        ]);

        try {
            app(MovieSourceBrowser::class)->run('search', 'Example Movie');
            $this->fail('A process startup exception must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Movie browser could not start:', $exception->getMessage());
            foreach ([$nodePath, $chromePath, $libraryPath, $cdpUrl, $scriptPath] as $sensitiveValue) {
                $this->assertStringNotContainsString($sensitiveValue, $exception->getMessage());
            }
        }

    }

    public function test_node_is_discovered_from_path_when_configured_without_a_path(): void
    {
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->once()->with('node')->andReturn('/usr/local/bin/node');
        $this->app->instance(ExecutableFinder::class, $finder);

        config([
            'movie_imports.node' => 'node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
        ]);
        Process::preventStrayProcesses();
        Process::fake([
            '*' => Process::result(output: '{"results":[]}'),
        ]);

        $results = app(MovieSourceBrowser::class)->run('search', 'Example Movie');

        $this->assertSame(['results' => []], $results);
        Process::assertRan(['/usr/local/bin/node', base_path('scripts/movie-source.mjs'), 'search', 'Example Movie']);
    }
}
