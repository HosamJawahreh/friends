<?php

namespace App\Support;

use App\Models\SeriesImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class SeriesImportCleaner
{
    public const REMOVABLE_STATUSES = ['partial', 'failed', 'cancelled'];

    private const ACTIVE_STATUSES = ['queued', 'starting', 'running', 'finalizing'];

    public function __construct(private SeriesImportProcessInspector $processInspector) {}

    public function cancelOrRemove(int $importId): string
    {
        return $this->change($importId, true);
    }

    public function removeTerminal(int $importId): string
    {
        return $this->change($importId, false);
    }

    private function change(int $importId, bool $cancelActive): string
    {
        $result = DB::transaction(function () use ($importId, $cancelActive): string {
            $import = SeriesImport::query()->lockForUpdate()->find($importId);
            if ($import === null) {
                return 'missing';
            }

            if (in_array($import->status, self::ACTIVE_STATUSES, true)) {
                if (! $cancelActive) {
                    return 'not_removable';
                }

                $import->update([
                    'status' => 'cancelled',
                    'phase' => 'Canceled',
                    'error' => null,
                ]);
                $import->items()->where('status', 'queued')->update(['status' => 'cancelled']);

                return 'cancelled';
            }

            $canRemoveCompletedSubtitleIssues = $import->status === 'complete' && $import->canRetrySubtitles();
            if (! in_array($import->status, self::REMOVABLE_STATUSES, true) && ! $canRemoveCompletedSubtitleIssues) {
                return 'not_removable';
            }

            if ($import->process_id !== null) {
                $processRunning = $this->processInspector->isRunning((int) $import->process_id, $importId);
                if ($processRunning === true) {
                    return 'running';
                }
                if ($processRunning === null) {
                    return 'process_unknown';
                }
            }

            $import->delete();

            return 'removed';
        });

        if ($result !== 'removed') {
            return $result;
        }

        if (! Storage::disk('local')->deleteDirectory('series/.imports/'.$importId)) {
            Log::warning('Series import was removed but its temporary directory could not be deleted.', [
                'import_id' => $importId,
            ]);

            return 'temporary_files_failed';
        }

        return 'removed';
    }
}
