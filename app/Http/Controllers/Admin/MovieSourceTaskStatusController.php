<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MovieSourceTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class MovieSourceTaskStatusController extends Controller
{
    public function __invoke(Request $request, string $taskId): JsonResponse
    {
        $task = MovieSourceTask::query()->where('task_id', $taskId)
            ->where('user_id', $request->user()->getKey())->firstOrFail();
        $heartbeat = Cache::get('movie-source:oracle-worker-heartbeat');
        $seenAt = is_array($heartbeat) ? strtotime((string) ($heartbeat['seen_at'] ?? '')) : false;
        $workerOnline = $seenAt !== false && $seenAt >= now()->subSeconds(15)->timestamp;

        return response()->json([
            'task_id' => $task->task_id,
            'operation' => $task->operation,
            'status' => $task->status,
            'phase' => $task->phase,
            'created_at' => $task->created_at?->toIso8601String(),
            'worker_online' => $workerOnline,
            'worker_seen_at' => $workerOnline ? $heartbeat['seen_at'] : null,
            'result' => $task->result_payload,
            'error_code' => $task->error_code,
            'error_message' => $task->error_message,
        ])->header('Cache-Control', 'no-store, private');
    }
}
