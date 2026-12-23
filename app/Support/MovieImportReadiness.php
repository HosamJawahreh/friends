<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

class MovieImportReadiness
{
    public function __construct(private ExecutableFinder $finder) {}

    public function check(): array
    {
        $missing = [];
        foreach (['ffmpeg' => 'ffmpeg_binary', 'ffprobe' => 'ffprobe_binary'] as $binary => $key) {
            $path = config('services.'.$key);
            $path = is_string($path) && $path !== '' ? $path : $this->finder->find($binary);
            $label = $key === 'ffmpeg_binary' ? 'FFmpeg' : 'FFprobe';
            if (! is_string($path) || $path === '' || ! is_file($path) || ! is_executable($path) || ! $this->runs($path)) {
                $missing[] = $label.' executable is unavailable to PHP. Set '.strtoupper(str_replace('_binary', '', $key)).'_BINARY to its full server path.';
            }
        }

        $phpBinary = config('movie_imports.php_binary', PHP_BINARY);
        if (! is_string($phpBinary) || $phpBinary === '' || ! $this->isCliPhp($phpBinary)) {
            $missing[] = 'A working PHP CLI is unavailable to the web process. Set MOVIE_IMPORT_PHP_BINARY to its full server path.';
        }

        $setsidBinary = config('movie_imports.setsid_binary', '/usr/bin/setsid');
        if (! is_string($setsidBinary) || $setsidBinary === '' || ! $this->runs($setsidBinary, '--version')) {
            $missing[] = 'The setsid executable is unavailable to the web process. Set MOVIE_IMPORT_SETSID_BINARY to its full server path.';
        }

        $disabledFunctions = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (! function_exists('exec') || in_array('exec', $disabledFunctions, true)) {
            $missing[] = 'PHP exec is disabled for the web process; detached movie imports cannot start.';
        }

        if (! is_writable(storage_path('framework')) || ! is_writable(storage_path('logs'))) {
            $missing[] = 'Laravel storage/framework and storage/logs must be writable by the web process.';
        }

        $caFile = config('services.ffmpeg_ca_file');
        if (is_string($caFile) && $caFile !== '' && ! is_readable($caFile)) {
            $missing[] = 'ffmpeg_ca_file';
        }

        return ['missing' => $missing, 'browser_mode' => 'QFilm direct HTTP'];
    }

    private function runs(string $path, string $argument = '-version'): bool
    {
        try {
            return Process::timeout(5)->run([$path, $argument])->successful();
        } catch (Throwable) {
            return false;
        }
    }

    private function isCliPhp(string $path): bool
    {
        try {
            $result = Process::timeout(5)->run([$path, '-r', 'echo PHP_SAPI;']);

            return $result->successful() && trim($result->output()) === 'cli';
        } catch (Throwable) {
            return false;
        }
    }
}
