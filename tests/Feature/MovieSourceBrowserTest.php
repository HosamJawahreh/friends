<?php

namespace Tests\Feature;

use App\Exceptions\MovieSourceBrowserException;
use App\Support\MovieBrowserSessionLimiter;
use App\Support\MovieSourceBrowser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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
        Process::assertRan([
            $nodePath,
            '--disable-wasm-trap-handler',
            base_path('scripts/movie-source.mjs'),
            'search',
            'Example Movie',
        ]);
    }

    public function test_search_passes_the_two_metadata_providers_to_the_oracle_worker(): void
    {
        $nodePath = '/opt/alt/alt-nodejs22/root/usr/bin/node';
        config([
            'movie_imports.node' => $nodePath,
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
        ]);
        Process::preventStrayProcesses();
        Process::fake([
            '*' => Process::result(output: '{"results":[]}'),
        ]);

        app(MovieSourceBrowser::class)->run('search', 'Joker', 'TopCinema');

        Process::assertRan([
            $nodePath,
            '--disable-wasm-trap-handler',
            base_path('scripts/movie-source.mjs'),
            'search',
            'Joker',
            'TopCinema',
        ]);
    }

    public function test_topcinema_download_resolution_uses_the_oracle_cdp_route(): void
    {
        config([
            'movie_imports.node' => '/opt/alt/alt-nodejs22/root/usr/bin/node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
        ]);
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::result(output: '{"site":"TopCinema","variants":[]}')]);

        $result = app(MovieSourceBrowser::class)->run('resolve', 'https://web6.topcinema.fan/joker/');

        $this->assertSame(['site' => 'TopCinema', 'variants' => []], $result);
        Process::assertRan(fn ($process): bool => $process->command === [
            '/opt/alt/alt-nodejs22/root/usr/bin/node',
            '--disable-wasm-trap-handler',
            base_path('scripts/movie-source.mjs'),
            'resolve',
            'https://web6.topcinema.fan/joker/',
        ] && ($process->environment['MOVIE_SOURCE_CDP_URL'] ?? null) === 'http://127.0.0.1:9222');
    }

    public function test_mycima_download_resolution_uses_the_oracle_cdp_route(): void
    {
        config([
            'movie_imports.node' => '/opt/alt/alt-nodejs22/root/usr/bin/node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
        ]);
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::result(output: '{"site":"MyCima","variants":[]}')]);

        $result = app(MovieSourceBrowser::class)->run('resolve', 'https://mycima.fly/film/', 'MyCima');

        $this->assertSame(['site' => 'MyCima', 'variants' => []], $result);
        Process::assertRan(fn ($process): bool => in_array('https://mycima.fly/film/', $process->command, true)
            && in_array('MyCima', $process->command, true)
            && ($process->environment['MOVIE_SOURCE_CDP_URL'] ?? null) === 'http://127.0.0.1:9222');
    }

    public function test_oracle_handoff_action_sends_json_on_stdin_and_passes_only_configured_endpoint_credentials(): void
    {
        $endpoint = 'https://friends.example/api/internal/oracle/v1/movie-imports';
        $token = str_repeat('handoff-secret-', 4);
        $payload = json_encode([
            'title' => 'Joker (2019)',
            'sources' => ['Aflaam' => 'https://aflaam.com/movie/920/joker'],
            'preferred_quality' => '720p',
            'idempotency_key' => 'joker-2019-test-key',
        ], JSON_THROW_ON_ERROR);
        config([
            'movie_imports.node' => '/opt/alt/alt-nodejs22/root/usr/bin/node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
            'movie_imports.oracle_import_endpoint' => $endpoint,
            'movie_imports.oracle_import_token' => $token,
        ]);
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::result(output: '{"accepted":true,"import_id":74,"queue_status":"queued"}')]);

        $result = app(MovieSourceBrowser::class)->run('handoff', $payload);

        $this->assertSame(74, $result['import_id']);
        Process::assertRan(fn ($process): bool => $process->command === [
            '/opt/alt/alt-nodejs22/root/usr/bin/node',
            '--disable-wasm-trap-handler',
            base_path('scripts/movie-source.mjs'),
            'handoff',
        ] && $process->input === $payload
            && ($process->environment['ORACLE_MOVIE_IMPORT_ENDPOINT'] ?? null) === $endpoint
            && ($process->environment['ORACLE_MOVIE_IMPORT_TOKEN'] ?? null) === $token
            && $process->timeout === 400);
    }

    public function test_topcinema_download_resolution_rejects_foreign_hosts_before_starting_node(): void
    {
        Process::preventStrayProcesses();
        Process::fake();

        try {
            app(MovieSourceBrowser::class)->run('resolve', 'https://topcinema.fan.example/joker/');
            $this->fail('A foreign host should not be sent to the Oracle worker.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Only configured movie metadata providers can be searched.', $exception->getMessage());
        }

        Process::assertNothingRan();
    }

    public function test_remote_cdp_uses_default_browser_context(): void
    {
        config([
            'movie_imports.node' => '/opt/alt/alt-nodejs22/root/usr/bin/node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
            'movie_imports.use_default_cdp_context' => true,
            'movie_imports.timeouts.challenge_wait_ms' => 20000,
        ]);
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::result(output: '{"results":[]}')]);

        app(MovieSourceBrowser::class)->run('search', 'Joker');

        Process::assertRan(fn ($process): bool => ($process->environment['MOVIE_SOURCE_USE_DEFAULT_CONTEXT'] ?? null) === '1'
            && ($process->environment['MOVIE_SOURCE_CDP_URL'] ?? null) === 'http://127.0.0.1:9222'
            && ($process->environment['MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS'] ?? null) === '30000'
            && ($process->environment['MOVIE_SOURCE_CHALLENGE_WAIT_MS'] ?? null) === '20000');
    }

    public function test_remote_cdp_default_context_can_be_disabled(): void
    {
        config([
            'movie_imports.node' => '/opt/alt/alt-nodejs22/root/usr/bin/node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
            'movie_imports.use_default_cdp_context' => false,
        ]);
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::result(output: '{"results":[]}')]);

        app(MovieSourceBrowser::class)->run('search', 'Joker');

        Process::assertRan(fn ($process): bool => ($process->environment['MOVIE_SOURCE_USE_DEFAULT_CONTEXT'] ?? null) === '0');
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
                '--disable-wasm-trap-handler',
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

    public function test_undici_diagnostic_executes_as_esm_without_launching_a_browser(): void
    {
        $nodePath = (new ExecutableFinder)->find('node');
        if ($nodePath === null) {
            $this->markTestSkipped('Node.js is unavailable in this test environment.');
        }

        config([
            'movie_imports.node' => $nodePath,
            'movie_imports.chrome' => '',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
            'movie_imports.ld_library_path' => '',
        ]);

        $diagnostic = app(MovieSourceBrowser::class)->runUndiciDiagnostic();

        $this->assertSame('UNDICI_WASM_OK', $diagnostic['undici_status']);
        $this->assertMatchesRegularExpression('/^v\d+\./', $diagnostic['node_version']);
        $this->assertIsBool($diagnostic['node_options_set']);
        $this->assertIsArray($diagnostic['node_options_memory_flags']);
        $this->assertIsInt($diagnostic['v8_heap_limit_bytes']);
        $this->assertIsString($diagnostic['proc_self_limits']);
    }

    public function test_chromium_diagnostic_returns_actual_launch_errors_without_paths(): void
    {
        $nodePath = (new ExecutableFinder)->find('node');
        if ($nodePath === null) {
            $this->markTestSkipped('Node.js is unavailable in this test environment.');
        }

        $chromePath = base_path('missing-chrome-diagnostic');
        config([
            'movie_imports.node' => $nodePath,
            'movie_imports.chrome' => $chromePath,
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
            'movie_imports.ld_library_path' => '',
        ]);

        $diagnostic = app(MovieSourceBrowser::class)->runChromiumDiagnostic();
        $diagnosticJson = json_encode($diagnostic, JSON_THROW_ON_ERROR);

        $this->assertSame('failed', $diagnostic['status']);
        $this->assertFalse($diagnostic['chrome_executable_accessible']);
        $this->assertIsArray($diagnostic['launch_exception']);
        $this->assertStringContainsString('connect ECONNREFUSED', $diagnostic['launch_exception']['message']);
        $this->assertStringContainsString('ENOENT', $diagnostic['spawn_exception']['message']);
        $this->assertStringContainsString('ENOENT', $diagnostic['direct_test']['spawn_error']['message']);
        $this->assertNotNull($diagnostic['chrome_exit_code']);
        $this->assertFalse($diagnostic['cdp_port_ever_available']);
        $this->assertIsArray($diagnostic['node_rlimit_as']);
        $this->assertStringNotContainsString($chromePath, $diagnosticJson);
        $this->assertStringNotContainsString('No diagnostic output', $diagnosticJson);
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
        Log::spy();

        $originalLibraryPath = getenv('LD_LIBRARY_PATH');
        $originalNodeOptions = getenv('NODE_OPTIONS');
        putenv('LD_LIBRARY_PATH=/private/test-library-path');
        putenv('NODE_OPTIONS=--max-old-space-size=private-test-value');
        try {
            app(MovieSourceBrowser::class)->run('search', 'Example Movie');
            $this->fail('A failed Node process must produce a diagnostic.');
        } catch (MovieSourceBrowserException $exception) {
            $this->assertStringContainsString('Movie browser exited with code 127:', $exception->getMessage());
            foreach ([$nodePath, $chromePath, $libraryPath, $cdpUrl, $scriptPath] as $sensitiveValue) {
                $this->assertStringNotContainsString($sensitiveValue, $exception->getMessage());
            }

            $diagnostic = $exception->runtimeDiagnostic;
            $this->assertSame(PHP_SAPI, $diagnostic['php_sapi']);
            $this->assertSame(ini_get('memory_limit'), $diagnostic['php_memory_limit']);
            $this->assertGreaterThan(0, $diagnostic['php_memory_usage_bytes']);
            $this->assertGreaterThan(0, $diagnostic['php_memory_peak_usage_bytes']);
            $this->assertSame(getmypid(), $diagnostic['php_pid']);
            $this->assertSame(['VmPeak', 'VmSize', 'VmRSS', 'Threads'], array_keys($diagnostic['proc_self_status']));
            $this->assertIsBool($diagnostic['ld_library_path_set']);
            $this->assertIsBool($diagnostic['node_options_set']);
            $this->assertArrayHasKey('node_is_executable', $diagnostic);
            $this->assertArrayHasKey('chrome_is_executable', $diagnostic);

            Log::shouldHaveReceived('info')->once()->withArgs(
                fn (string $message, array $context): bool => $message === 'Movie browser PHP runtime before Node launch.'
                    && $context['diagnostic_id'] === $exception->diagnosticId
                    && array_key_exists('proc_self_cgroup', $context)
                    && is_array($context['proc_self_status'])
                    && $context['ld_library_path_set'] === true
                    && $context['node_options_set'] === true
                    && ! array_key_exists('LD_LIBRARY_PATH', $context)
                    && ! array_key_exists('NODE_OPTIONS', $context)
                    && ! str_contains(serialize($context), '/private/test-library-path')
                    && ! str_contains(serialize($context), 'private-test-value'),
            );
        } finally {
            if ($originalLibraryPath === false) {
                putenv('LD_LIBRARY_PATH');
            } else {
                putenv('LD_LIBRARY_PATH='.$originalLibraryPath);
            }

            if ($originalNodeOptions === false) {
                putenv('NODE_OPTIONS');
            } else {
                putenv('NODE_OPTIONS='.$originalNodeOptions);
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
        Process::assertRan([
            '/usr/local/bin/node',
            '--disable-wasm-trap-handler',
            base_path('scripts/movie-source.mjs'),
            'search',
            'Example Movie',
        ]);
    }

    public function test_browser_session_slots_are_shared_across_limiter_instances(): void
    {
        config([
            'movie_imports.browser_sessions.limit' => 1,
            'movie_imports.browser_sessions.queue_timeout_seconds' => 0,
        ]);
        $firstSession = Cache::lock('movie-source-browser-session:1', 60);

        $this->assertTrue($firstSession->get());

        $operationRan = false;
        try {
            (new MovieBrowserSessionLimiter)->run(function () use (&$operationRan): void {
                $operationRan = true;
            });
            $this->fail('A second browser session must not start while the global slot is occupied.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('browser sessions are busy', $exception->getMessage());
        } finally {
            $firstSession->release();
        }

        $this->assertFalse($operationRan);
    }
}
