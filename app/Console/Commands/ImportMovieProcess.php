<?php

namespace App\Console\Commands;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Support\MovieImportConcurrencySlots;
use App\Support\MovieSourceRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ImportMovieProcess extends Command
{
    protected $signature = 'friends:movie-import {importId : The movie_imports record ID}';

    protected $description = 'Run one movie import in an independent PHP process.';

    public function handle(MovieImportConcurrencySlots $slots, MovieSourceRegistry $sources): int
    {
        $id = filter_var($this->argument('importId'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Invalid movie import ID.');

            return self::FAILURE;
        }
        $import = MovieImport::query()->find($id);
        if ($import === null || ! $sources->supports($import->source) || $import->status !== 'queued') {
            return self::SUCCESS;
        }

        $claimed = MovieImport::query()->whereKey($id)->where('status', 'queued')->whereNull('process_id')->update([
            'process_id' => getmypid(),
            'phase' => 'Queued',
        ]);
        if ($claimed === 0 && MovieImport::query()->whereKey($id)->where('status', 'queued')->where('process_id', getmypid())->doesntExist()) {
            return self::SUCCESS;
        }

        $slot = null;
        try {
            while (true) {
                $import = MovieImport::query()->find($id);
                if ($import === null || $import->status !== 'queued' || $import->process_id !== getmypid()) {
                    return self::SUCCESS;
                }

                $slot = $slots->tryAcquire();
                if (is_resource($slot)) {
                    break;
                }

                sleep(1);
            }

            $started = MovieImport::query()->whereKey($id)->where('status', 'queued')->where('process_id', getmypid())->update([
                'status' => 'starting',
                'phase' => 'Resolving',
            ]);
            if ($started === 0) {
                return self::SUCCESS;
            }

            app()->call([new ImportMovie((int) $id), 'handle']);
        } catch (Throwable $exception) {
            Log::error('Detached movie import process failed.', [
                'import_id' => $id,
                'provider' => $import->source,
                'exception' => $exception::class,
            ]);
            MovieImport::query()->whereKey($id)->where('process_id', getmypid())->whereIn('status', ['queued', 'starting', 'running'])->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => 'The detached movie import process encountered an unexpected error. Retry this import.',
            ]);
            $this->error('Movie import process failed.');

            return self::FAILURE;
        } finally {
            MovieImport::query()->whereKey($id)->where('process_id', getmypid())->update(['process_id' => null]);
            if (is_resource($slot)) {
                $slots->release($slot);
            }
        }

        return self::SUCCESS;
    }
}
