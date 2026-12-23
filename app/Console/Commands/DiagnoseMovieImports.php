<?php

namespace App\Console\Commands;

use App\Models\MovieImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DiagnoseMovieImports extends Command
{
    protected $signature = 'friends:movie-import-diagnose {--title=}';

    protected $description = 'Show sanitized movie import records and legacy queue job ownership.';

    public function handle(): int
    {
        $title = trim((string) $this->option('title'));
        $imports = MovieImport::query()->when($title !== '', fn ($query) => $query->where('title', 'like', '%'.$title.'%'))
            ->latest()->limit(20)->get(['id', 'title', 'source', 'status', 'phase', 'process_id', 'created_at']);
        $this->table(['Import', 'Title', 'Source', 'Status', 'Phase', 'PID', 'Created'], $imports->map(fn (MovieImport $import): array => [
            $import->id, $import->title, $import->source, $import->status, $import->phase, $import->process_id, $import->created_at,
        ])->all());

        if (! DB::getSchemaBuilder()->hasTable('jobs')) {
            $this->info('No jobs table exists.');

            return self::SUCCESS;
        }
        $jobs = DB::table('jobs')->where(function ($query): void {
            $query->where('queue', 'movie-imports')->orWhere('payload', 'like', '%ImportMovie%');
        })->latest('id')->limit(100)->get(['id', 'queue', 'attempts', 'created_at', 'payload']);
        $rows = $jobs->map(function (object $job) use ($title): ?array {
            $payload = json_decode((string) $job->payload, true);
            $class = (string) data_get($payload, 'displayName', data_get($payload, 'data.commandName', 'unknown'));
            $serializedCommand = (string) data_get($payload, 'data.command', '');
            $importId = preg_match('/s:8:"importId";i:(\d+);/', $serializedCommand, $matches) === 1
                ? (int) $matches[1]
                : null;
            if ($importId === null && preg_match('/s:9:"import_id";i:(\d+);/', $serializedCommand, $matches) === 1) {
                $importId = (int) $matches[1];
            }
            $associatedImports = $importId === null
                ? collect()
                : MovieImport::query()->whereKey($importId)->get(['id', 'title', 'status', 'process_id']);
            if ($associatedImports->isEmpty() && preg_match('/s:5:"title";s:\d+:"([^"\\\\]*(?:\\\\.[^"\\\\]*)*)";/', $serializedCommand, $titleMatches) === 1) {
                $associatedImports = MovieImport::query()->where('title', stripcslashes($titleMatches[1]))
                    ->latest()->limit(5)->get(['id', 'title', 'status', 'process_id']);
            }
            $processStates = $associatedImports->map(fn (MovieImport $import): string => $import->process_id
                ? ($this->isMovieImportProcessRunning((int) $import->process_id, (int) $import->getKey()) ? 'running' : 'not running')
                : 'no PID')->unique()->implode(', ');
            if ($title !== ''
                && ! str_contains(mb_strtolower($associatedImports->pluck('title')->implode(' ').' '.$serializedCommand), mb_strtolower($title))) {
                return null;
            }

            return [
                $job->id,
                $job->queue,
                $job->attempts,
                $class,
                $associatedImports->pluck('id')->implode(', ') ?: '-',
                $processStates ?: 'no linked import',
                max(0, now()->timestamp - (int) $job->created_at).'s',
            ];
        })->filter()->values();
        $this->table(['Job', 'Queue', 'Attempts', 'Class', 'Import ID(s)', 'Process', 'Age'], $rows->all());

        return self::SUCCESS;
    }

    private function isMovieImportProcessRunning(int $processId, int $importId): bool
    {
        $commandLine = @file_get_contents('/proc/'.$processId.'/cmdline');
        if (! is_string($commandLine)) {
            return false;
        }

        return str_contains($commandLine, "friends:movie-import\0".$importId."\0");
    }
}
