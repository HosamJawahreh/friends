<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

class MovieImportReadiness
{
    public function __construct(private MovieSourceBrowser $browser, private ExecutableFinder $finder) {}

    /** @return array{missing: array<int, string>, browser_mode: string} */
    public function check(): array
    {
        $missing = [];
        $node = $this->browser->nodeExecutablePath();
        if ($node === null || ! $this->runs($node, '--version', $this->browser->runtimeEnvironment())) {
            $missing[] = 'Node.js executable is unavailable to PHP.';
        }
        if (! is_file(base_path('node_modules/playwright-core/package.json'))) {
            $missing[] = 'Playwright package is missing from this deployment.';
        }

        $cdp = trim((string) config('movie_imports.cdp_url'));
        $browserMode = $cdp !== '' ? 'Remote Chromium CDP configured' : 'Local Chromium';
        if ($cdp !== '') {
            if (! filter_var($cdp, FILTER_VALIDATE_URL) || ! in_array(parse_url($cdp, PHP_URL_SCHEME), ['http', 'https'], true)) {
                $missing[] = 'Remote Chromium CDP URL is invalid.';
            }
        } else {
            $chrome = (string) config('movie_imports.chrome');
            $chrome = $chrome !== '' ? $chrome : ($this->finder->find('google-chrome') ?: $this->finder->find('chromium') ?: $this->finder->find('chromium-browser'));
            if (! $chrome || ! is_executable($chrome)) {
                $missing[] = 'Local Chromium executable is unavailable and no remote CDP URL is configured.';
            }
        }

        foreach (['ffmpeg' => 'FFmpeg', 'ffprobe' => 'FFprobe'] as $binary => $label) {
            $configuredPath = config('services.'.$binary.'_binary');
            $path = is_string($configuredPath) && $configuredPath !== ''
                ? $configuredPath
                : $this->finder->find($binary);
            if ($path === null || ! is_file($path) || ! is_executable($path) || ! $this->runs($path, '-version')) {
                $missing[] = $label.' executable is unavailable to PHP. Set '.strtoupper($binary).'_BINARY to its full server path.';
            }
        }

        return ['missing' => $missing, 'browser_mode' => $browserMode];
    }

    /** @param array<string, string> $environment */
    private function runs(string $executable, string $argument, array $environment = []): bool
    {
        try {
            return Process::env($environment)->timeout(5)->run([$executable, $argument])->successful();
        } catch (Throwable) {
            return false;
        }
    }
}
