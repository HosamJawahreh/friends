<?php

namespace App\Console\Commands;

use App\Models\SeriesImport;
use App\Support\SeriesImportCleaner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

#[Signature('friends:prune-series-imports {--force : Delete partial, failed, and cancelled series imports}')]
#[Description('Remove terminal series import records and their temporary files')]
class PruneSeriesImports extends Command
{
    public function handle(SeriesImportCleaner $cleaner): int
    {
        $force = (bool) $this->option('force');
        $counts = ['removed' => 0, 'pending' => 0, 'failed' => 0];

        SeriesImport::query()
            ->whereIn('status', SeriesImportCleaner::REMOVABLE_STATUSES)
            ->orderBy('id')
            ->chunkById(100, function (Collection $imports) use ($cleaner, $force, &$counts): void {
                foreach ($imports as $import) {
                    if (! $force) {
                        $counts['removed']++;

                        continue;
                    }

                    $result = $cleaner->removeTerminal((int) $import->getKey());
                    if ($result === 'removed') {
                        $counts['removed']++;
                    } elseif (in_array($result, ['running', 'process_unknown'], true)) {
                        $counts['pending']++;
                        $this->components->warn("Import {$import->getKey()} was kept because its process has not safely stopped.");
                    } else {
                        $counts['failed']++;
                        $this->components->error("Import {$import->getKey()} could not be removed ({$result}).");
                    }
                }
            });

        if (! $force) {
            $this->components->info(
                "Dry run: {$counts['removed']} partial, failed, or cancelled import(s) found. ".
                'No records changed. Rerun with --force to remove them.',
            );

            return self::SUCCESS;
        }

        $this->components->info(
            "Removed {$counts['removed']} series import(s); {$counts['pending']} still shutting down; ".
            "{$counts['failed']} cleanup failure(s). Completed episodes were not changed.",
        );

        return $counts['failed'] + $counts['pending'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
