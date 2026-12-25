<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use Throwable;

class SeriesImportProcessInspector
{
    public function isRunning(int $processId, int $importId): ?bool
    {
        if ($processId < 2 || $importId < 1) {
            return false;
        }

        try {
            $result = Process::timeout(3)->run(['ps', '-ww', '-p', (string) $processId, '-o', 'args=']);
        } catch (Throwable) {
            return null;
        }

        if (! $result->successful()) {
            return $result->exitCode() === 1 ? false : null;
        }

        return preg_match('/(?:^|\s)friends:series-import\s+'.preg_quote((string) $importId, '/').'(?=\s|$)/', trim($result->output())) === 1;
    }
}
