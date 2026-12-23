<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MovieSourceTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MovieSourceTaskStatusController extends Controller
{
    public function __invoke(Request $request, string $taskId): JsonResponse
    {
        $task = MovieSourceTask::query()->where('task_id', $taskId)
            ->where('user_id', $request->user()->getKey())->firstOrFail();

        return response()->json([
            'task_id' => $task->task_id,
            'operation' => $task->operation,
            'status' => $task->status,
            'result' => $task->result_payload,
            'error_code' => $task->error_code,
            'error_message' => $task->error_message,
        ])->header('Cache-Control', 'no-store, private');
    }
}
