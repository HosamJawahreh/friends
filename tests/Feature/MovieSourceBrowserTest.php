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

    public function test_node_process_failure_is_reported(): void
    {
        config([
            'movie_imports.node' => '/opt/alt/alt-nodejs22/root/usr/bin/node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
        ]);
        Process::preventStrayProcesses();
        Process::fake([
            '*' => Process::result(errorOutput: 'Node could not start', exitCode: 127),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Movie browser exited with code 127: Node could not start');

        app(MovieSourceBrowser::class)->run('search', 'Example Movie');
    }

    public function test_node_start_failure_is_reported(): void
    {
        config([
            'movie_imports.node' => '/opt/alt/alt-nodejs22/root/usr/bin/node',
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
        ]);
        Process::preventStrayProcesses();
        Process::fake([
            '*' => fn () => throw new RuntimeException('Simulated process startup failure'),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Movie browser could not start: Simulated process startup failure');

        app(MovieSourceBrowser::class)->run('search', 'Example Movie');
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
