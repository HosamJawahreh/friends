<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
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
        if (! config('movie_imports.cdp_url')) {
            $chrome = $chrome !== '' ? $chrome : ($this->executableFinder->find('google-chrome') ?: $this->executableFinder->find('chromium') ?: $this->executableFinder->find('chromium-browser') ?: '');
            if ($chrome === '' || ! is_executable($chrome)) {
                throw new RuntimeException('Chrome is unavailable to PHP. Install Chrome or set MOVIE_SOURCE_CHROME to its full executable path.');
            }
        }

        $command = [$node, $script, $action, $value];

        if ($site !== null) {
            $command[] = $site;
        }

        try {
            $result = Process::env([
                'MOVIE_SOURCE_CDP_URL' => (string) config('movie_imports.cdp_url'),
                'MOVIE_SOURCE_CHROME' => $chrome,
            ])->timeout(120)->run($command);
        } catch (Throwable $exception) {
            throw new RuntimeException('Movie browser could not start: '.$exception->getMessage(), previous: $exception);
        }

        if ($result->failed()) {
            $detail = trim($result->errorOutput()) ?: trim($result->output());
            throw new RuntimeException('Movie browser exited with code '.$result->exitCode().': '.($detail ?: 'No diagnostic output. Check server process restrictions.'));
        }

        $data = json_decode($result->output(), true);

        if (! is_array($data)) {
            throw new RuntimeException('Movie source browser returned an invalid response.');
        }

        return $data;
    }
}
