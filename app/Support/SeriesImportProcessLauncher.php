<?php

namespace App\Support;

use App\Models\SeriesImport;
use RuntimeException;

class SeriesImportProcessLauncher
{
    public function launch(SeriesImport $import): int
    {
        if ($import->status !== 'queued') {
            throw new RuntimeException('Only queued series imports can be launched.');
        }

        $php = trim((string) config('movie_imports.php_binary', PHP_BINARY));
        $artisan = base_path('artisan');
        $logDirectory = storage_path('logs/series-imports');
        if (! is_dir($logDirectory) && ! mkdir($logDirectory, 0750, true) && ! is_dir($logDirectory)) {
            throw new RuntimeException('Unable to create the series import log directory.');
        }

        $log = $logDirectory.'/import-'.$import->getKey().'.log';
        $setsid = trim((string) config('movie_imports.setsid_binary', '/usr/bin/setsid'));
        if ($php === '' || $setsid === '' || ! is_file($artisan) || ! is_executable($artisan)) {
            throw new RuntimeException('The PHP CLI path, Artisan entry point, or setsid path is unavailable.');
        }
        if (! function_exists('exec')) {
            throw new RuntimeException('PHP exec is unavailable to the web process.');
        }

        $command = 'nohup '.escapeshellarg($setsid).' '.escapeshellarg($php).' '.escapeshellarg($artisan)
            .' friends:series-import '.escapeshellarg((string) $import->getKey())
            .' >> '.escapeshellarg($log).' 2>&1 < /dev/null & child=$!; kill -0 "$child" 2>/dev/null || exit 1; printf "%s\\n" "$child"';
        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);
        $pid = isset($output[0]) ? (int) trim($output[0]) : 0;
        if ($exitCode !== 0 || $pid < 2) {
            throw new RuntimeException('The detached series import process could not be started.');
        }

        return $pid;
    }
}
