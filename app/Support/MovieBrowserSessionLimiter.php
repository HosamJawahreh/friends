<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

class MovieBrowserSessionLimiter
{
    public function run(callable $operation, ?int $minimumLeaseSeconds = null): mixed
    {
        $limit = max(1, (int) config('movie_imports.browser_sessions.limit', 2));
        $queueTimeout = max(0, (int) config('movie_imports.browser_sessions.queue_timeout_seconds', 90));
        $leaseSeconds = max(
            (int) config('movie_imports.browser_sessions.lock_seconds', 240),
            (int) config('movie_imports.timeouts.overall_search_seconds', 150) + 30,
            (int) config('movie_imports.timeouts.resolve_seconds', 120) + 30,
            $minimumLeaseSeconds ?? 0,
        );
        $deadline = microtime(true) + $queueTimeout;

        do {
            for ($slot = 1; $slot <= $limit; $slot++) {
                $lock = Cache::lock('movie-source-browser-session:'.$slot, $leaseSeconds);
                if (! $lock->get()) {
                    continue;
                }

                try {
                    return $operation();
                } finally {
                    $lock->release();
                }
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            usleep((int) min(100_000, max(1_000, ($deadline - microtime(true)) * 1_000_000)));
        } while (true);

        throw new RuntimeException('BROWSER_INFRASTRUCTURE_ERROR: browser sessions are busy; the request timed out in the queue.');
    }
}
