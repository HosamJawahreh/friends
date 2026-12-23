<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MovieImport;
use App\Models\MovieSourceTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OracleMovieTaskController extends Controller
{
    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'task_id' => ['nullable', 'uuid'],
            'phase' => ['nullable', 'string', 'in:idle,claiming,searching_aflaam,resolving_download,returning_results'],
        ]);
        $taskId = $data['task_id'] ?? null;
        if ($taskId !== null) {
            $task = MovieSourceTask::query()->where('task_id', $taskId)->where('status', 'running')->first();
            if (! $task) {
                return response()->json(['message' => 'Task lease is no longer active.'], 409);
            }
            $task->update(['phase' => $data['phase'] ?? 'working']);
        }

        Cache::put('movie-source:oracle-worker-heartbeat', [
            'seen_at' => now()->toIso8601String(),
            'task_id' => $taskId,
            'phase' => $data['phase'] ?? 'idle',
        ], now()->addSeconds(45));

        return response()->json(['acknowledged' => true, 'seen_at' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function claim(): JsonResponse
    {
        $claimLock = Cache::lock('oracle-aflaam:task-claim', 5);
        if (! $claimLock->get()) {
            return response()->json(null, 204)->header('Cache-Control', 'no-store, private');
        }

        try {
            $task = DB::transaction(function (): ?MovieSourceTask {
                $now = now();
                MovieSourceTask::query()->where('status', 'running')
                    ->whereNotNull('lease_expires_at')->where('lease_expires_at', '<=', $now)
                    ->update(['status' => 'queued', 'claimed_at' => null, 'lease_expires_at' => null]);

                $activeCount = MovieSourceTask::query()->where('status', 'running')
                    ->where('lease_expires_at', '>', $now)->count();
                if ($activeCount >= (int) config('movie_imports.oracle_worker_session_limit', 1)) {
                    return null;
                }

                $task = MovieSourceTask::query()->where('status', 'queued')
                    ->orderBy('created_at')->orderBy('id')->lockForUpdate()->first();
                if (! $task) {
                    return null;
                }

                $task->update([
                    'status' => 'running',
                    'attempts' => $task->attempts + 1,
                    'claimed_at' => $now,
                    'lease_expires_at' => $now->copy()->addSeconds((int) config('movie_imports.oracle_task_lease_seconds', 600)),
                ]);

                return $task->fresh();
            });

            if (! $task) {
                return response()->json(null, 204)->header('Cache-Control', 'no-store, private');
            }

            return response()->json([
                'task_id' => $task->task_id,
                'operation' => $task->operation,
                'request' => $task->request_payload,
                'attempt' => $task->attempts,
            ])->header('Cache-Control', 'no-store, private');
        } finally {
            $claimLock->release();
        }
    }

    public function complete(Request $request, string $taskId): JsonResponse
    {
        $task = $this->runningTask($taskId);
        if ($task->operation === 'search') {
            $data = $request->validate([
                'task_id' => ['required', 'uuid'],
                'attempt' => ['required', 'integer', 'min:1'],
                'provider' => ['required', 'in:Aflaam'],
                'query' => ['required', 'string', 'min:3', 'max:100'],
                'search_status' => ['required', 'in:MATCH_FOUND,NO_MATCH,NO_RESULTS_RETURNED'],
                'raw_count' => ['required', 'integer', 'min:0', 'max:500'],
                'results' => ['required', 'array', 'max:50'],
                'results.*.external_id' => ['required', 'string', 'max:100'],
                'results.*.title' => ['required', 'string', 'max:255'],
                'results.*.original_title' => ['nullable', 'string', 'max:255'],
                'results.*.year' => ['nullable', 'integer', 'min:1870', 'max:'.((int) date('Y') + 5)],
                'results.*.type' => ['required', 'in:movie'],
                'results.*.description' => ['nullable', 'string', 'max:5000'],
                'results.*.poster_url' => ['nullable', 'string', 'url', 'max:2048'],
                'results.*.genres' => ['sometimes', 'array', 'max:30'],
                'results.*.genres.*' => ['string', 'max:100'],
                'results.*.director' => ['sometimes', 'array', 'max:30'],
                'results.*.director.*' => ['string', 'max:255'],
                'results.*.writers' => ['sometimes', 'array', 'max:30'],
                'results.*.writers.*' => ['string', 'max:255'],
                'results.*.cast' => ['sometimes', 'array', 'max:100'],
                'results.*.cast.*' => ['string', 'max:255'],
                'results.*.imdb_rating' => ['nullable', 'numeric', 'min:0', 'max:10'],
                'results.*.original_language' => ['nullable', 'string', 'max:100'],
                'results.*.subtitle_languages' => ['sometimes', 'array', 'max:10'],
                'results.*.subtitle_languages.*' => ['string', 'max:100'],
                'results.*.source_url' => ['required', 'string', 'url', 'max:2048'],
                'results.*.quality_options' => ['sometimes', 'array', 'max:20'],
                'results.*.quality_options.*.quality' => ['required', 'string', 'regex:/^\d{3,4}p$/'],
                'results.*.quality_options.*.displayed_size' => ['nullable', 'string', 'max:100'],
                'results.*.quality_options.*.download_page_url' => ['required', 'string', 'url', 'max:2048'],
            ]);
            $this->assertCallbackAttempt($task, $data['task_id'], (int) $data['attempt']);
            if ($data['query'] !== ($task->request_payload['query'] ?? null)) {
                throw ValidationException::withMessages(['query' => 'The result query does not match the claimed task.']);
            }
            foreach ($request->input('results', []) as $rawResult) {
                foreach (['media_url', 'fresh_media_url', 'download_url', 'cookie'] as $forbiddenField) {
                    if (is_array($rawResult) && array_key_exists($forbiddenField, $rawResult)) {
                        throw ValidationException::withMessages(['results' => 'Search results cannot contain media URLs or cookies.']);
                    }
                }
            }
            foreach ($data['results'] as $index => $result) {
                $this->assertAflaamUrl($result['source_url'], '/^\/movie\/\d+\/[a-z0-9-]+\/?$/iu', 'source_url');
                $sourcePath = (string) parse_url($result['source_url'], PHP_URL_PATH);
                if (preg_match('/^\/movie\/(\d+)\//iu', $sourcePath, $identifierMatch) !== 1
                    || $result['external_id'] !== $identifierMatch[1]) {
                    throw ValidationException::withMessages([
                        "results.$index.external_id" => 'The external ID must match the numeric identifier in the Aflaam detail URL.',
                    ]);
                }
                $this->assertAflaamUrl($result['poster_url'] ?? null, null, 'poster_url');
                foreach ($result['quality_options'] ?? [] as $quality) {
                    $this->assertAflaamUrl($quality['download_page_url'], '/^\/download\/\d+\/\d+\/[a-z0-9-]+\/?$/iu', 'download_page_url');
                }
            }

            $payload = [
                'task_id' => $task->task_id,
                'attempt' => (int) $data['attempt'],
                'provider' => 'Aflaam',
                'query' => $data['query'],
                'search_status' => $data['search_status'],
                'raw_count' => $data['raw_count'],
                'results' => $data['results'],
            ];
        } else {
            $data = $request->validate([
                'task_id' => ['required', 'uuid'],
                'attempt' => ['required', 'integer', 'min:1'],
                'accepted' => ['required', 'accepted'],
                'import_id' => ['required', 'integer', 'min:1'],
                'queue_status' => ['required', 'string', 'max:24'],
            ]);
            $this->assertCallbackAttempt($task, $data['task_id'], (int) $data['attempt']);
            $payload = [
                'task_id' => $task->task_id,
                'attempt' => (int) $data['attempt'],
                'import_id' => $data['import_id'],
                'accepted' => true,
                'queue_status' => $data['queue_status'],
            ];
        }

        $task->update([
            'status' => 'completed',
            'result_payload' => $payload,
            'error_code' => null,
            'error_message' => null,
            'lease_expires_at' => null,
            'completed_at' => now(),
        ]);

        return response()->json(['task_id' => $task->task_id, 'status' => 'completed'])
            ->header('Cache-Control', 'no-store, private');
    }

    public function fail(Request $request, string $taskId): JsonResponse
    {
        $task = $this->runningTask($taskId);
        $data = $request->validate([
            'task_id' => ['required', 'uuid'],
            'attempt' => ['required', 'integer', 'min:1'],
            'error_code' => ['required', 'string', 'max:64', 'regex:/^[A-Z0-9_]+$/'],
            'message' => ['required', 'string', 'max:500'],
        ]);
        $this->assertCallbackAttempt($task, $data['task_id'], (int) $data['attempt']);
        $message = preg_replace('~https?://\S+~iu', '[redacted URL]', $data['message']) ?? 'Oracle task failed.';
        $message = preg_replace('/((?:cookie|authorization)\s*:\s*)[^\r\n]+/iu', '$1[redacted]', $message) ?? $message;

        $task->update([
            'status' => 'failed',
            'error_code' => $data['error_code'],
            'error_message' => mb_substr($message, 0, 500),
            'lease_expires_at' => null,
            'completed_at' => now(),
        ]);
        $existingImportId = $task->request_payload['existing_import_id'] ?? null;
        if ($task->operation === 'resolve' && is_numeric($existingImportId)) {
            MovieImport::query()->whereKey((int) $existingImportId)->where('status', 'starting')->update([
                'status' => 'failed',
                'phase' => 'Aflaam resolution failed',
                'error' => mb_substr($message, 0, 800),
            ]);
        }

        return response()->json(['task_id' => $task->task_id, 'status' => 'failed'])
            ->header('Cache-Control', 'no-store, private');
    }

    private function runningTask(string $taskId): MovieSourceTask
    {
        return MovieSourceTask::query()->where('task_id', $taskId)
            ->where('status', 'running')->firstOrFail();
    }

    private function assertCallbackAttempt(MovieSourceTask $task, string $receivedTaskId, int $attempt): void
    {
        if (! hash_equals($task->task_id, $receivedTaskId) || $task->attempts !== $attempt
            || $task->lease_expires_at?->isPast()) {
            abort(409, 'This Oracle task lease has expired or was replaced.');
        }
    }

    private function assertAflaamUrl(?string $value, ?string $pathPattern, string $field): void
    {
        if ($value === null) {
            return;
        }
        $url = parse_url($value);
        $host = strtolower((string) ($url['host'] ?? ''));
        $hostAllowed = $host === 'aflaam.com'
            || ($field === 'poster_url' && str_ends_with($host, '.aflaam.com'));
        if (! is_array($url) || strtolower((string) ($url['scheme'] ?? '')) !== 'https'
            || ! $hostAllowed
            || isset($url['user']) || isset($url['pass']) || isset($url['port'])
            || ($pathPattern !== null && preg_match($pathPattern, (string) ($url['path'] ?? '')) !== 1)) {
            throw ValidationException::withMessages([$field => 'The Aflaam URL is not approved.']);
        }
    }
}
