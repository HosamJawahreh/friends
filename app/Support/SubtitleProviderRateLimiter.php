<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class SubtitleProviderRateLimiter
{
    public function wait(string $provider, ?float $deadlineAt = null): bool
    {
        $intervalMilliseconds = max(
            0,
            (int) config("services.subtitle_search.providers.{$provider}.minimum_interval_ms", 1000),
        );
        if ($intervalMilliseconds === 0) {
            return $deadlineAt === null || microtime(true) < $deadlineAt;
        }

        if ($deadlineAt !== null && $deadlineAt <= microtime(true)) {
            return false;
        }
        $blockSeconds = $deadlineAt === null
            ? 15
            : min(15, max(1, (int) ceil($deadlineAt - microtime(true))));

        return Cache::lock("subtitle-provider:{$provider}:request-interval", 30)
            ->block($blockSeconds, function () use ($intervalMilliseconds, $provider, $deadlineAt): bool {
                $lastRequestAt = Cache::get("subtitle-provider:{$provider}:last-request-at");
                if (is_numeric($lastRequestAt)) {
                    $delay = ($intervalMilliseconds / 1000) - (microtime(true) - (float) $lastRequestAt);
                    if ($delay > 0) {
                        if ($deadlineAt !== null && microtime(true) + $delay >= $deadlineAt) {
                            return false;
                        }

                        usleep((int) ceil($delay * 1_000_000));
                    }
                }
                if ($deadlineAt !== null && microtime(true) >= $deadlineAt) {
                    return false;
                }

                Cache::put(
                    "subtitle-provider:{$provider}:last-request-at",
                    microtime(true),
                    now()->addMinutes(2),
                );

                return true;
            });
    }
}
