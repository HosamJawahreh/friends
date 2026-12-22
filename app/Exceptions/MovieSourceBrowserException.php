<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class MovieSourceBrowserException extends RuntimeException
{
    /**
     * @param  array{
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
     * }  $runtimeDiagnostic
     */
    public function __construct(
        string $message,
        public readonly string $diagnosticId,
        public readonly array $runtimeDiagnostic,
        ?Throwable $previous = null,
        public readonly string $status = 'INFRASTRUCTURE_ERROR',
    ) {
        parent::__construct($message, previous: $previous);
    }
}
