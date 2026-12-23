<?php

namespace App\Support;

class MovieImportConcurrencySlots
{
    /** @return resource|null */
    public function tryAcquire(): mixed
    {
        $limit = max(1, (int) config('movie_imports.max_concurrent_processes', 2));
        $directory = storage_path('framework/movie-import-locks');
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Unable to create movie import process locks.');
        }

        for ($index = 0; $index < $limit; $index++) {
            $handle = fopen($directory.'/slot-'.$index.'.lock', 'c');
            if ($handle !== false && flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        return null;
    }

    /** @param resource $slot */
    public function release(mixed $slot): void
    {
        if (is_resource($slot)) {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
    }
}
