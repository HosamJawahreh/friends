<?php

namespace App\Support;

use App\Exceptions\MovieSourceBrowserException;
use ErrorException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

class MovieSourceBrowser
{
    public function __construct(private ExecutableFinder $executableFinder) {}

    public function nodeExecutablePath(): ?string
    {
        $node = (string) config('movie_imports.node');

        if (str_starts_with($node, DIRECTORY_SEPARATOR)) {
            return $node;
        }

        return str_contains($node, DIRECTORY_SEPARATOR)
            ? (is_executable($node) ? $node : null)
            : $this->executableFinder->find($node);
    }

    /** @return array<string, mixed> */
    public function run(string $action, string $value, ?string $site = null): array
    {
        $node = $this->nodeExecutablePath();
        if ($node === null) {
            throw new RuntimeException('Node.js is unavailable to PHP. Set MOVIE_SOURCE_NODE to its full executable path on this server.');
        }

        $script = base_path('scripts/movie-source.mjs');
        if (! is_file($script)) {
            throw new RuntimeException('The movie source worker script is missing from this deployment.');
        }
        if (! is_file(base_path('node_modules/playwright-core/package.json'))) {
            throw new RuntimeException('The movie browser package is missing. Run npm ci in the deployed application directory.');
        }

        $chrome = (string) config('movie_imports.chrome');
        $cdpUrl = (string) config('movie_imports.cdp_url');
        if ($cdpUrl === '') {
            $chrome = $chrome !== '' ? $chrome : ($this->executableFinder->find('google-chrome') ?: $this->executableFinder->find('chromium') ?: $this->executableFinder->find('chromium-browser') ?: '');
            if ($chrome === '' || ! is_executable($chrome)) {
                throw new RuntimeException('Chrome is unavailable to PHP. Install Chrome or set MOVIE_SOURCE_CHROME to its full executable path.');
            }
        }

        $configuredLibraryPath = (string) config('movie_imports.ld_library_path');
        $inheritedLibraryPath = getenv('LD_LIBRARY_PATH');
        $inheritedLibraryPath = is_string($inheritedLibraryPath) ? $inheritedLibraryPath : '';

        $processEnvironment = [
            'MOVIE_SOURCE_CDP_URL' => $cdpUrl,
            'MOVIE_SOURCE_CHROME' => $chrome,
        ];

        if ($configuredLibraryPath !== '') {
            $processEnvironment['LD_LIBRARY_PATH'] = $configuredLibraryPath;
            if ($inheritedLibraryPath !== '') {
                $processEnvironment['LD_LIBRARY_PATH'] .= PATH_SEPARATOR.$inheritedLibraryPath;
            }
        }

        $command = [$node, $script, $action, $value];

        if ($site !== null) {
            $command[] = $site;
        }

        $sensitiveValues = array_merge(
            [$node, $script, $chrome, $cdpUrl],
            array_filter(explode(PATH_SEPARATOR, $configuredLibraryPath)),
            array_filter(explode(PATH_SEPARATOR, $inheritedLibraryPath)),
        );

        $diagnosticId = (string) Str::uuid();
        $runtimeDiagnostic = $this->runtimeDiagnostic($node, $chrome);
        Log::info('Movie browser PHP runtime before Node launch.', [
            'diagnostic_id' => $diagnosticId,
            ...$runtimeDiagnostic,
        ]);

        try {
            $result = Process::env($processEnvironment)->timeout(120)->run($command);
        } catch (Throwable $exception) {
            $detail = $this->redactSensitiveValues($exception->getMessage(), $sensitiveValues);
            throw new MovieSourceBrowserException(
                'Movie browser could not start: '.$detail,
                $diagnosticId,
                $runtimeDiagnostic,
                $exception,
            );
        }

        if ($result->failed()) {
            $detail = trim($result->errorOutput()) ?: trim($result->output());
            $detail = $this->redactSensitiveValues($detail, $sensitiveValues);
            throw new MovieSourceBrowserException(
                'Movie browser exited with code '.$result->exitCode().': '.($detail ?: 'No diagnostic output. Check server process restrictions.'),
                $diagnosticId,
                $runtimeDiagnostic,
            );
        }

        $data = json_decode($result->output(), true);

        if (! is_array($data)) {
            throw new RuntimeException('Movie source browser returned an invalid response.');
        }

        return $data;
    }

    /**
     * @return array{
     *     php_sapi: string,
     *     php_memory_limit: string|false,
     *     php_memory_usage_bytes: int,
     *     php_memory_peak_usage_bytes: int,
     *     php_pid: int|false,
     *     proc_self_cgroup: string|null,
     *     proc_self_status: array{VmPeak: string|null, VmSize: string|null, VmRSS: string|null, Threads: string|null},
     *     node_is_executable: bool|null,
     *     chrome_is_executable: bool|null,
     *     ld_library_path_set: bool,
     *     node_options_set: bool
     * }
     */
    private function runtimeDiagnostic(string $node, string $chrome): array
    {
        $ldLibraryPath = getenv('LD_LIBRARY_PATH');
        $nodeOptions = getenv('NODE_OPTIONS');

        return [
            'php_sapi' => PHP_SAPI,
            'php_memory_limit' => ini_get('memory_limit'),
            'php_memory_usage_bytes' => memory_get_usage(true),
            'php_memory_peak_usage_bytes' => memory_get_peak_usage(true),
            'php_pid' => getmypid(),
            'proc_self_cgroup' => $this->readProcFile('/proc/self/cgroup'),
            'proc_self_status' => $this->procStatusDiagnostic(),
            'node_is_executable' => $this->executableDiagnostic($node),
            'chrome_is_executable' => $this->executableDiagnostic($chrome),
            'ld_library_path_set' => is_string($ldLibraryPath) && $ldLibraryPath !== '',
            'node_options_set' => is_string($nodeOptions) && $nodeOptions !== '',
        ];
    }

    /**
     * @return array{VmPeak: string|null, VmSize: string|null, VmRSS: string|null, Threads: string|null}
     */
    private function procStatusDiagnostic(): array
    {
        $status = [
            'VmPeak' => null,
            'VmSize' => null,
            'VmRSS' => null,
            'Threads' => null,
        ];
        $contents = $this->readProcFile('/proc/self/status');

        if ($contents === null) {
            return $status;
        }

        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^(VmPeak|VmSize|VmRSS|Threads):\s*(.+)$/', $line, $matches) === 1) {
                $status[$matches[1]] = trim($matches[2]);
            }
        }

        return $status;
    }

    private function readProcFile(string $path): ?string
    {
        try {
            $contents = file_get_contents($path);
        } catch (ErrorException) {
            return null;
        }

        return is_string($contents) ? trim($contents) : null;
    }

    private function executableDiagnostic(string $path): ?bool
    {
        if ($path === '') {
            return null;
        }

        try {
            return is_executable($path);
        } catch (ErrorException) {
            return null;
        }
    }

    /**
     * @param  array<int, string>  $sensitiveValues
     */
    private function redactSensitiveValues(string $message, array $sensitiveValues): string
    {
        foreach ($sensitiveValues as $sensitiveValue) {
            if ($sensitiveValue !== '' && (str_starts_with($sensitiveValue, DIRECTORY_SEPARATOR) || str_contains($sensitiveValue, '://'))) {
                $message = str_replace($sensitiveValue, '[redacted]', $message);
            }
        }

        return $message;
    }
}
