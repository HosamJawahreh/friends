<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

class MovieImportReadiness
{
    public function __construct(private ExecutableFinder $finder) {}

    /** @return array{missing: array<int, string>, browser_mode: string} */
    public function check(): array
    {
        $missing = [];
        foreach (['ffmpeg' => 'FFmpeg', 'ffprobe' => 'FFprobe'] as $binary => $label) {
            $configuredPath = config('services.'.$binary.'_binary');
            $path = is_string($configuredPath) && $configuredPath !== ''
                ? $configuredPath
                : $this->finder->find($binary);
            if ($path === null || ! is_file($path) || ! is_executable($path) || ! $this->runs($path)) {
                $missing[] = $label.' executable is unavailable to PHP. Set '.strtoupper($binary).'_BINARY to its full server path.';
            }
        }

        return ['missing' => $missing, 'browser_mode' => 'Oracle Aflaam worker'];
    }

    private function runs(string $executable): bool
    {
        try {
            return Process::timeout(5)->run([$executable, '-version'])->successful();
        } catch (Throwable) {
            return false;
        }
    }
}
