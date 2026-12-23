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
    public function __construct(
        private ExecutableFinder $executableFinder,
        private MovieBrowserSessionLimiter $sessionLimiter,
    ) {}

    /** @return array<string, string> */
    public function runtimeEnvironment(): array
    {
        return $this->processSettings()['environment'];
    }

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

    /**
     * @param  list<string>|null  $verificationTitles
     * @return array<string, mixed>
     */
    public function run(string $action, string $value, ?string $site = null, ?array $verificationTitles = null): array
    {
        $providers = array_filter(array_map('trim', explode(',', $site ?? implode(',', config('movie_imports.providers')))));
        $host = parse_url($value, PHP_URL_HOST);
        $allowedMovieHosts = ['aflaam.com', 'mycima.fly', 'azrak.cddn.space', 'af2.dl365s.com', 'topcineema.guru', 'web6.topcinema.fan', 'topcineema.com', 'web.topcineema.com'];
        $handoff = $action === 'handoff' ? json_decode($value, true) : null;
        $validHandoff = is_array($handoff)
            && is_string($handoff['title'] ?? null)
            && is_array($handoff['sources'] ?? null)
            && $handoff['sources'] !== []
            && array_diff(array_keys($handoff['sources']), config('movie_imports.providers')) === []
            && collect($handoff['sources'])->every(fn (mixed $url, mixed $provider): bool => is_string($url)
                && in_array($provider, config('movie_imports.providers'), true)
                && parse_url($url, PHP_URL_SCHEME) === 'https'
                && parse_url($url, PHP_URL_USER) === null
                && parse_url($url, PHP_URL_PASS) === null
                && parse_url($url, PHP_URL_PORT) === null
                && collect(config('movie_imports.provider_hosts.'.$provider, []))->contains(
                    fn (string $allowedHost): bool => parse_url($url, PHP_URL_HOST) === $allowedHost,
                ))
            && is_string($handoff['preferred_quality'] ?? null)
            && preg_match('/^\d{3,4}p$/', $handoff['preferred_quality']) === 1
            && is_string($handoff['idempotency_key'] ?? null)
            && preg_match('/^[A-Za-z0-9._:-]{16,128}$/', $handoff['idempotency_key']) === 1;
        if (! in_array($action, ['search', 'resolve', 'handoff'], true)
            || ($action === 'search' && array_diff($providers, config('movie_imports.providers')) !== [])
            || ($action === 'resolve' && (parse_url($value, PHP_URL_SCHEME) !== 'https'
                || parse_url($value, PHP_URL_USER) !== null
                || parse_url($value, PHP_URL_PASS) !== null
                || ! in_array($host, $allowedMovieHosts, true)
                || ($site !== null && ! in_array($site, config('movie_imports.providers'), true))))
            || ($action === 'handoff' && (! $validHandoff || $site !== null || $verificationTitles !== null))) {
            throw new RuntimeException('Only configured movie metadata providers can be searched.');
        }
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

        $processSettings = $this->processSettings();

        $command = [$node, '--disable-wasm-trap-handler', $script, $action];

        if ($action !== 'handoff') {
            $command[] = $value;
        }

        if ($site !== null) {
            $command[] = $site;
        }

        if ($verificationTitles !== null) {
            $command[] = json_encode($verificationTitles, JSON_THROW_ON_ERROR);
        }

        $sensitiveValues = array_merge(
            [$node, $script],
            $processSettings['sensitive_values'],
        );

        $diagnosticId = (string) Str::uuid();
        $runtimeDiagnostic = $this->runtimeDiagnostic($node, $processSettings['chrome']);
        $searchTimeout = (int) config('movie_imports.timeouts.overall_search_seconds', 150);
        $resolveTimeout = (int) config('movie_imports.timeouts.resolve_seconds', 120);
        $overallTimeout = match ($action) {
            'search' => $searchTimeout,
            'handoff' => ($resolveTimeout * count(config('movie_imports.providers'))) + 30,
            default => $resolveTimeout,
        };
        $input = $action === 'handoff' ? $value : null;
        Log::info('Movie browser PHP runtime before Node launch.', [
            'diagnostic_id' => $diagnosticId,
            ...$runtimeDiagnostic,
        ]);

        try {
            $result = $this->sessionLimiter->run(
                fn () => Process::env($processSettings['environment'])
                    ->input($input)
                    ->timeout($overallTimeout + 10)
                    ->run($command),
                $overallTimeout + 30,
            );
        } catch (Throwable $exception) {
            $detail = $this->redactSensitiveValues($exception->getMessage(), $sensitiveValues);
            throw new MovieSourceBrowserException(
                'Movie browser could not start: '.$detail,
                $diagnosticId,
                $runtimeDiagnostic,
                $exception,
                'INFRASTRUCTURE_ERROR',
            );
        }

        if ($result->failed()) {
            $detail = trim($result->errorOutput()) ?: trim($result->output());
            $detail = $this->redactSensitiveValues($detail, $sensitiveValues);
            throw new MovieSourceBrowserException(
                'Movie browser exited with code '.$result->exitCode().': '.($detail ?: 'No diagnostic output. Check server process restrictions.'),
                $diagnosticId,
                $runtimeDiagnostic,
                status: str_starts_with($detail, 'BROWSER_INFRASTRUCTURE_ERROR:')
                    ? 'INFRASTRUCTURE_ERROR'
                    : 'PROVIDER_ERROR',
            );
        }

        $data = json_decode($result->output(), true);

        if (! is_array($data)) {
            throw new MovieSourceBrowserException(
                'Movie source browser returned an invalid response.',
                $diagnosticId,
                $runtimeDiagnostic,
                status: 'INFRASTRUCTURE_ERROR',
            );
        }

        return $data;
    }

    /**
     * @return array{
     *     undici_status: string,
     *     failure: string|null,
     *     node_version: string|null,
     *     node_options_set: bool|null,
     *     node_options_memory_flags: array<int, string>,
     *     v8_heap_limit_bytes: int|null,
     *     proc_self_limits: string|null,
     *     cgroup_memory_usage: string|null,
     *     cgroup_memory_limit: string|null
     * }
     */
    public function runUndiciDiagnostic(): array
    {
        $node = $this->nodeExecutablePath();

        if ($node === null) {
            return $this->failedUndiciDiagnostic('Node.js is unavailable to PHP.');
        }

        $processSettings = null;
        $sensitiveValues = [$node, base_path()];
        $source = <<<'JS'
import { readFile } from 'node:fs/promises';
import { getHeapStatistics } from 'node:v8';

const readText = async path => {
    try {
        return (await readFile(path, 'utf8')).trim();
    } catch {
        return null;
    }
};

const cgroupMemory = async () => {
    const cgroup = await readText('/proc/self/cgroup') || '';
    const v2Group = cgroup.split('\n').find(line => line.startsWith('0::'))?.slice(3);
    const v1Group = cgroup.split('\n').map(line => line.split(':'))
        .find(([, controllers]) => controllers?.split(',').includes('memory'))?.[2];
    const v2Suffix = v2Group?.replace(/^\/+/, '').replace(/\/+$/, '');
    const v1Suffix = v1Group?.replace(/^\/+/, '').replace(/\/+$/, '');
    const candidates = [];

    if (v2Suffix !== undefined) {
        const groupPath = v2Suffix ? `/${v2Suffix}` : '';
        candidates.push([
            `/sys/fs/cgroup${groupPath}/memory.current`,
            `/sys/fs/cgroup${groupPath}/memory.max`,
        ]);
    }

    if (v1Suffix !== undefined) {
        const groupPath = v1Suffix ? `/${v1Suffix}` : '';
        candidates.push([
            `/sys/fs/cgroup/memory${groupPath}/memory.usage_in_bytes`,
            `/sys/fs/cgroup/memory${groupPath}/memory.limit_in_bytes`,
        ]);
    }

    candidates.push(
        ['/sys/fs/cgroup/memory.current', '/sys/fs/cgroup/memory.max'],
        ['/sys/fs/cgroup/memory/memory.usage_in_bytes', '/sys/fs/cgroup/memory/memory.limit_in_bytes'],
    );

    for (const [usagePath, limitPath] of candidates) {
        const usage = await readText(usagePath);
        const limit = await readText(limitPath);
        if (usage !== null || limit !== null) {
            return { usage, limit };
        }
    }

    return { usage: null, limit: null };
};

const nodeOptions = process.env.NODE_OPTIONS || '';
const optionTokens = nodeOptions.match(/(?:[^\s"']+|"[^"]*"|'[^']*')+/g)
    ?.map(token => token.replace(/^(['"])(.*)\1$/, '$2')) || [];
const memoryFlagNames = [
    '--max-old-space-size',
    '--max-semi-space-size',
    '--initial-old-space-size',
    '--huge-max-old-generation-size',
    '--no-huge-max-old-generation-size',
    '--stack-size',
];
const nodeOptionsMemoryFlags = [];

for (let index = 0; index < optionTokens.length; index++) {
    const token = optionTokens[index];
    const flag = memoryFlagNames.find(name => token === name || token.startsWith(`${name}=`));
    if (!flag) continue;

    let value = token.startsWith(`${flag}=`) ? token.slice(flag.length + 1) : null;
    if (value === null && /^\d+$/.test(optionTokens[index + 1] || '')) {
        value = optionTokens[++index];
    }

    nodeOptionsMemoryFlags.push(value !== null && /^\d+$/.test(value) ? `${flag}=${value}` : flag);
}

const report = {
    undici_status: 'FAILED',
    failure: null,
    node_version: process.version,
    node_options_set: nodeOptions !== '',
    node_options_memory_flags: [...new Set(nodeOptionsMemoryFlags)],
    v8_heap_limit_bytes: getHeapStatistics().heap_size_limit,
    proc_self_limits: await readText('/proc/self/limits'),
    cgroup_memory_usage: null,
    cgroup_memory_limit: null,
};

const memory = await cgroupMemory();
report.cgroup_memory_usage = memory.usage;
report.cgroup_memory_limit = memory.limit;

const errorDetails = error => {
    const messages = [];
    const seen = new Set();
    while (error && !seen.has(error)) {
        seen.add(error);
        messages.push(error.stack || `${error.name}: ${error.message}`);
        error = error.cause;
    }

    return messages.join('\nCaused by: ');
};

try {
    await fetch('http://127.0.0.1:49151', { signal: AbortSignal.timeout(5000) });
    report.undici_status = 'UNDICI_WASM_OK';
} catch (error) {
    if (error?.cause?.code === 'ECONNREFUSED' || error?.code === 'ECONNREFUSED') {
        report.undici_status = 'UNDICI_WASM_OK';
    } else {
        report.failure = errorDetails(error);
    }
}

console.log(JSON.stringify(report));
if (report.undici_status !== 'UNDICI_WASM_OK') {
    process.exitCode = 1;
}
JS;

        try {
            $processSettings = $this->processSettings();
            $sensitiveValues = array_merge($sensitiveValues, $processSettings['sensitive_values']);
            $result = Process::env($processSettings['environment'])
                ->timeout(15)
                ->run([$node, '--disable-wasm-trap-handler', '--input-type=module', '-e', $source]);
        } catch (Throwable $exception) {
            return $this->failedUndiciDiagnostic(
                $this->redactSensitiveValues($exception->getMessage(), $sensitiveValues),
            );
        }

        $report = json_decode($result->output(), true);

        if (is_array($report) && array_key_exists('undici_status', $report)) {
            if (is_string($report['failure'] ?? null)) {
                $report['failure'] = $this->redactSensitiveValues($report['failure'], $sensitiveValues);
            }

            return $report;
        }

        $failure = trim($result->errorOutput()) ?: trim($result->output());

        return $this->failedUndiciDiagnostic(
            $this->redactSensitiveValues($failure ?: 'Node returned no diagnostic output.', $sensitiveValues),
        );
    }

    /**
     * @return array{
     *     undici_status: string,
     *     failure: string,
     *     node_version: null,
     *     node_options_set: null,
     *     node_options_memory_flags: array<int, string>,
     *     v8_heap_limit_bytes: null,
     *     proc_self_limits: null,
     *     cgroup_memory_usage: null,
     *     cgroup_memory_limit: null
     * }
     */
    private function failedUndiciDiagnostic(string $failure): array
    {
        return [
            'undici_status' => 'FAILED',
            'failure' => $failure,
            'node_version' => null,
            'node_options_set' => null,
            'node_options_memory_flags' => [],
            'v8_heap_limit_bytes' => null,
            'proc_self_limits' => null,
            'cgroup_memory_usage' => null,
            'cgroup_memory_limit' => null,
        ];
    }

    /**
     * @return array{
     *     status: string,
     *     chrome_executable_accessible: bool|null,
     *     configured_library_directory_accessible: bool|null,
     *     navigation_succeeded: bool,
     *     node_rlimit_as: array{soft: string, hard: string}|null,
     *     chrome_pid: int|null,
     *     chrome_exit_code: int|null,
     *     chrome_exit_signal: string|null,
     *     chrome_rlimit_as: array{soft: string, hard: string}|null,
     *     rlimit_as_matches: bool|null,
     *     cdp_port_ever_available: bool,
     *     launch_exception: array{name: string|null, message: string, stack: string}|null,
     *     spawn_exception: array{name: string|null, message: string, stack: string}|null,
     *     browser_logs: array<int, array<string, string>>,
     *     stderr: string,
     *     stderr_truncated: bool,
     *     direct_test: array<string, mixed>|null,
     *     node_stderr: string,
     *     node_exit_code: int|null,
     *     process_error: string|null
     * }
     */
    public function runChromiumDiagnostic(): array
    {
        $node = $this->nodeExecutablePath();

        if ($node === null) {
            return $this->failedChromiumDiagnostic('Node.js is unavailable to PHP.', []);
        }

        $sensitiveValues = [$node, base_path()];

        try {
            $processSettings = $this->processSettings();
        } catch (Throwable $exception) {
            return $this->failedChromiumDiagnostic(
                $this->formatDiagnosticException($exception),
                $sensitiveValues,
            );
        }

        $sensitiveValues = array_merge($sensitiveValues, $processSettings['sensitive_values']);
        $script = base_path('scripts/movie-chrome-diagnostic.mjs');

        try {
            $result = Process::env($processSettings['environment'])
                ->path(base_path())
                ->timeout(120)
                ->run([$node, '--disable-wasm-trap-handler', $script]);
        } catch (Throwable $exception) {
            return $this->failedChromiumDiagnostic(
                $this->formatDiagnosticException($exception),
                $sensitiveValues,
            );
        }

        $report = json_decode($result->output(), true);

        if (is_array($report) && is_string($report['status'] ?? null)) {
            $report['node_stderr'] = trim($result->errorOutput());
            $report['node_exit_code'] = $result->exitCode();

            return $this->sanitizeChromiumDiagnostic($report, $sensitiveValues);
        }

        $processError = trim($result->errorOutput()) ?: trim($result->output());

        return $this->failedChromiumDiagnostic($processError, $sensitiveValues, $result->exitCode());
    }

    /**
     * @param  array<int, string>  $sensitiveValues
     * @return array<string, mixed>
     */
    private function failedChromiumDiagnostic(string $processError, array $sensitiveValues, ?int $exitCode = null): array
    {
        return $this->sanitizeChromiumDiagnostic([
            'status' => 'failed',
            'chrome_executable_accessible' => null,
            'configured_library_directory_accessible' => null,
            'navigation_succeeded' => false,
            'node_rlimit_as' => null,
            'chrome_pid' => null,
            'chrome_exit_code' => null,
            'chrome_exit_signal' => null,
            'chrome_rlimit_as' => null,
            'rlimit_as_matches' => null,
            'cdp_port_ever_available' => false,
            'launch_exception' => null,
            'spawn_exception' => null,
            'browser_logs' => [],
            'stderr' => '',
            'stderr_truncated' => false,
            'direct_test' => null,
            'node_stderr' => '',
            'node_exit_code' => $exitCode,
            'process_error' => $processError,
        ], $sensitiveValues);
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<int, string>  $sensitiveValues
     * @return array<string, mixed>
     */
    private function sanitizeChromiumDiagnostic(array $report, array $sensitiveValues): array
    {
        foreach ($report as $key => $value) {
            if (is_string($value)) {
                $report[$key] = $this->sanitizeDiagnosticText($value, $sensitiveValues);
            } elseif (is_array($value)) {
                $report[$key] = $this->sanitizeDiagnosticArray($value, $sensitiveValues);
            }
        }

        return $report;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<int, string>  $sensitiveValues
     * @return array<array-key, mixed>
     */
    private function sanitizeDiagnosticArray(array $values, array $sensitiveValues): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $values[$key] = $this->sanitizeDiagnosticText($value, $sensitiveValues);
            } elseif (is_array($value)) {
                $values[$key] = $this->sanitizeDiagnosticArray($value, $sensitiveValues);
            }
        }

        return $values;
    }

    /**
     * @param  array<int, string>  $sensitiveValues
     */
    private function sanitizeDiagnosticText(string $message, array $sensitiveValues): string
    {
        $message = $this->redactSensitiveValues($message, $sensitiveValues);

        return preg_replace('~(?<![\w:<])/(?:[^/\s"\'<>]+/)*[^/\s"\'<>]*~', '[filesystem path]', $message) ?? $message;
    }

    private function formatDiagnosticException(Throwable $exception): string
    {
        $stack = $exception->getTraceAsString();

        return $exception::class.': '.$exception->getMessage().($stack !== '' ? "\n".$stack : '');
    }

    /**
     * @return array{
     *     chrome: string,
     *     cdp_url: string,
     *     environment: array<string, string>,
     *     sensitive_values: array<int, string>
     * }
     */
    private function processSettings(): array
    {
        $chrome = (string) config('movie_imports.chrome');
        $cdpUrl = (string) config('movie_imports.cdp_url');
        if ($cdpUrl === '') {
            throw new RuntimeException('The Oracle Chromium CDP tunnel is not configured. Set MOVIE_SOURCE_CDP_URL to the existing SSH tunnel endpoint.');
        }

        $configuredLibraryPath = (string) config('movie_imports.ld_library_path');
        $inheritedLibraryPath = getenv('LD_LIBRARY_PATH');
        $inheritedLibraryPath = is_string($inheritedLibraryPath) ? $inheritedLibraryPath : '';

        $environment = [
            'MOVIE_SOURCE_CDP_URL' => $cdpUrl,
            'MOVIE_SOURCE_USE_DEFAULT_CONTEXT' => config('movie_imports.use_default_cdp_context', true) ? '1' : '0',
            'MOVIE_SOURCE_CHROME' => $chrome,
            'MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS' => (string) config('movie_imports.timeouts.cdp_connect_ms', 10000),
            'MOVIE_SOURCE_CONTEXT_TIMEOUT_MS' => (string) config('movie_imports.timeouts.context_creation_ms', 10000),
            'MOVIE_SOURCE_NAVIGATION_TIMEOUT_MS' => (string) config('movie_imports.timeouts.page_navigation_ms', 12000),
            'MOVIE_SOURCE_CHALLENGE_WAIT_MS' => (string) config('movie_imports.timeouts.challenge_wait_ms', 20000),
            'MOVIE_SOURCE_PROVIDER_TIMEOUT_MS' => (string) config('movie_imports.timeouts.provider_search_ms', 45000),
            'MOVIE_SOURCE_HTTP_TIMEOUT_MS' => (string) config('movie_imports.timeouts.http_request_ms', 12000),
            'MOVIE_SOURCE_METADATA_TIMEOUT_MS' => (string) config('movie_imports.timeouts.metadata_ms', 15000),
            'MOVIE_SOURCE_OVERALL_SEARCH_TIMEOUT_MS' => (string) (config('movie_imports.timeouts.overall_search_seconds', 150) * 1000),
            'MOVIE_SOURCE_RESOLVE_TIMEOUT_MS' => (string) (config('movie_imports.timeouts.resolve_seconds', 120) * 1000),
            'MOVIE_AUTHORIZED_MEDIA_HOSTS' => implode(',', config('movie_imports.authorized_media_hosts', [])),
            'ORACLE_MOVIE_IMPORT_ENDPOINT' => (string) config('movie_imports.oracle_import_endpoint', ''),
            'ORACLE_MOVIE_IMPORT_TOKEN' => (string) config('movie_imports.oracle_import_token', ''),
        ];

        if ($configuredLibraryPath !== '') {
            $environment['LD_LIBRARY_PATH'] = $configuredLibraryPath;
            if ($inheritedLibraryPath !== '') {
                $environment['LD_LIBRARY_PATH'] .= PATH_SEPARATOR.$inheritedLibraryPath;
            }
        }

        return [
            'chrome' => $chrome,
            'cdp_url' => $cdpUrl,
            'environment' => $environment,
            'sensitive_values' => array_merge(
                [$chrome, $cdpUrl],
                array_filter([(string) config('movie_imports.oracle_import_token', '')]),
                array_filter(explode(PATH_SEPARATOR, $configuredLibraryPath)),
                array_filter(explode(PATH_SEPARATOR, $inheritedLibraryPath)),
            ),
        ];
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
            if ($sensitiveValue !== '') {
                $message = str_replace($sensitiveValue, '[redacted]', $message);
            }
        }

        return $message;
    }
}
