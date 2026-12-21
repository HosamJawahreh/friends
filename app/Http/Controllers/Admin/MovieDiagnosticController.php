<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Support\PrivateMediaLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class MovieDiagnosticController extends Controller
{
    public function show(
        Movie $movie,
        PrivateMediaLibrary $mediaLibrary,
        ExecutableFinder $executableFinder,
    ): JsonResponse {
        $absolutePath = $mediaLibrary->path($movie->disk_path);
        $result = [
            'movie_id' => $movie->id,
            'title' => $movie->title,
            'disk_path' => $movie->disk_path,
            'file_exists' => $absolutePath !== null && is_file($absolutePath),
            'file_readable' => $absolutePath !== null && is_readable($absolutePath),
            'file_size_bytes' => $absolutePath !== null && is_file($absolutePath) ? filesize($absolutePath) : null,
            'php_sapi' => PHP_SAPI,
            'post_max_size' => ini_get('post_max_size'),
            'memory_limit' => ini_get('memory_limit'),
            'matched_disk_files' => Storage::disk('local')->files('movies'),
            'video_codec' => null,
            'audio_codec' => null,
        ];

        if ($absolutePath === null) {
            return response()->json($result);
        }

        $ffprobe = $executableFinder->find('ffprobe');

        if (is_string($ffprobe) && is_file($ffprobe) && is_executable($ffprobe)) {
            $process = new Process([
                $ffprobe,
                '-v',
                'error',
                '-show_entries',
                'stream=codec_name,codec_type',
                '-of',
                'json',
                $absolutePath,
            ]);
            $process->setTimeout(120);
            $process->run();

            if ($process->isSuccessful()) {
                $probe = json_decode($process->getOutput(), true);

                foreach (($probe['streams'] ?? []) as $stream) {
                    if (($stream['codec_type'] ?? null) === 'video') {
                        $result['video_codec'] = $stream['codec_name'] ?? null;
                    }

                    if (($stream['codec_type'] ?? null) === 'audio') {
                        $result['audio_codec'] = $stream['codec_name'] ?? null;
                    }
                }
            } else {
                throw new ProcessFailedException($process);
            }
        } else {
            $result['ffprobe'] = 'unavailable';
        }

        return response()->json($result);
    }
}
