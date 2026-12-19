<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\WatchProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WatchProgressController extends Controller
{
    public function store(Request $request, Episode $episode): JsonResponse
    {
        abort_unless($episode->is_available, 404);

        $data = $request->validate([
            'position' => ['required', 'numeric', 'min:0'],
            'duration' => ['nullable', 'numeric', 'gt:0'],
        ]);

        $duration = isset($data['duration']) ? round((float) $data['duration'], 2) : null;
        $position = round((float) $data['position'], 2);

        if ($duration !== null) {
            $position = min($position, $duration);
        }

        $completed = $duration !== null && $position >= max(0, $duration - 10);

        $progress = WatchProgress::query()->updateOrCreate(
            [
                'user_id' => $request->user()->id,
                'episode_id' => $episode->id,
            ],
            [
                'position_seconds' => $position,
                'duration_seconds' => $duration,
                'completed_at' => $completed ? now() : null,
            ],
        );

        return response()->json([
            'position' => $progress->position_seconds,
            'completed' => $progress->completed_at !== null,
        ]);
    }
}
