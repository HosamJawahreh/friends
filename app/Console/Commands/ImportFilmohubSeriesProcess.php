<?php

namespace App\Console\Commands;

use App\Jobs\ImportFilmohubSeries;
use App\Models\SeriesImport;
use App\Support\MovieImportConcurrencySlots;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('friends:series-import {importId : The series_imports record ID}')]
#[Description('Run one series import in an independent PHP process.')]
class ImportFilmohubSeriesProcess extends Command
{
    public function handle(MovieImportConcurrencySlots $slots): int
    {
        $id = filter_var($this->argument('importId'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Invalid series import ID.');

            return self::FAILURE;
        }

        $claimed = SeriesImport::query()->whereKey($id)->where('status', 'queued')->whereNull('process_id')->update([
            'status' => 'starting',
            'process_id' => getmypid(),
            'phase' => 'Waiting for a download slot',
        ]);
        if ($claimed === 0) {
            return self::SUCCESS;
        }

        $slot = null;
        try {
            while (true) {
                $import = SeriesImport::query()->find($id);
                if ($import === null || $import->status !== 'starting' || $import->process_id !== getmypid()) {
                    return self::SUCCESS;
                }

                $slot = $slots->tryAcquire();
                if (is_resource($slot)) {
                    break;
                }

                sleep(1);
            }

            $started = SeriesImport::query()->whereKey($id)->where('status', 'starting')->where('process_id', getmypid())->update([
                'phase' => 'Preparing episodes',
            ]);
            if ($started === 0) {
                return self::SUCCESS;
            }

            app()->call([new ImportFilmohubSeries((int) $id), 'handle']);
        } catch (Throwable $exception) {
            Log::error('Detached series import process failed.', [
                'import_id' => $id,
                'exception' => $exception::class,
            ]);
            SeriesImport::query()->whereKey($id)->where('process_id', getmypid())->whereIn('status', ['starting', 'running'])->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => 'The series import process encountered an unexpected error. Retry failed episodes.',
            ]);
            $this->error('Series import process failed.');

            return self::FAILURE;
        } finally {
            SeriesImport::query()->whereKey($id)->where('process_id', getmypid())->update(['process_id' => null]);
            if (is_resource($slot)) {
                $slots->release($slot);
            }
        }

        return self::SUCCESS;
    }
}
