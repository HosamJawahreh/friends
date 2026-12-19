<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Episode;
use App\Support\EpisodeFilename;
use App\Support\EpisodePosterGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\File as FileRule;
use Illuminate\View\View;
use Symfony\Component\Process\ExecutableFinder;

class EpisodeUploadController extends Controller
{
    private const SEASON_EPISODE_TOTALS = [
        1 => 24,
        2 => 24,
        3 => 25,
        4 => 24,
        5 => 24,
        6 => 25,
        7 => 24,
        8 => 24,
        9 => 24,
        10 => 18,
    ];

    public function index(): View
    {
        $availableCounts = Episode::query()
            ->where('is_available', true)
            ->selectRaw('season_number, COUNT(*) AS episode_count')
            ->groupBy('season_number')
            ->pluck('episode_count', 'season_number');

        $seasons = [];

        foreach (self::SEASON_EPISODE_TOTALS as $seasonNumber => $expectedEpisodeCount) {
            $availableEpisodeCount = (int) $availableCounts->get($seasonNumber, 0);

            $seasons[] = [
                'number' => $seasonNumber,
                'expected' => $expectedEpisodeCount,
                'available' => $availableEpisodeCount,
                'percentage' => min(100, (int) round($availableEpisodeCount / $expectedEpisodeCount * 100)),
            ];
        }

        return view('admin.episodes.index', ['seasons' => $seasons]);
    }

    public function season(int $season): View
    {
        abort_unless(isset(self::SEASON_EPISODE_TOTALS[$season]), 404);

        $episodes = Episode::query()
            ->where('season_number', $season)
            ->where('is_available', true)
            ->orderBy('episode_number')
            ->get();

        return view('admin.episodes.season', [
            'seasonNumber' => $season,
            'expectedEpisodeCount' => self::SEASON_EPISODE_TOTALS[$season],
            'episodes' => $episodes,
        ]);
    }

    public function store(
        Request $request,
        EpisodePosterGenerator $posterGenerator,
        ExecutableFinder $executableFinder,
    ): JsonResponse {
        $data = $request->validate([
            'episode' => [
                'required',
                FileRule::types(['mp4'])->max('500mb'),
                'extensions:mp4',
            ],
            'season' => ['nullable', 'integer', 'between:1,10'],
        ], [
            'episode.required' => 'Choose one episode file to upload.',
            'episode.file' => 'The selected episode could not be read as an uploaded file.',
            'episode.max' => 'Each episode must be 500 MB or smaller.',
            'episode.extensions' => 'Episode filenames must use the .mp4 extension.',
            'episode.mimes' => 'Only valid MP4 video content can be uploaded.',
            'season.between' => 'Choose a season from 1 to 10.',
        ]);

        $file = $data['episode'];
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $metadata = EpisodeFilename::parse($filename);

        if ($metadata === null) {
            return response()->json([
                'message' => 'The filename must contain an episode code such as S05E01.',
            ], 422);
        }

        if (isset($data['season']) && (int) $data['season'] !== $metadata['season']) {
            return response()->json([
                'message' => sprintf('This page accepts Season %02d episodes only.', (int) $data['season']),
            ], 422);
        }

        $expectedEpisodeCount = self::SEASON_EPISODE_TOTALS[$metadata['season']];

        if ($metadata['episode'] > $expectedEpisodeCount) {
            return response()->json([
                'message' => sprintf(
                    'Season %02d has episodes numbered from E01 through E%02d.',
                    $metadata['season'],
                    $expectedEpisodeCount,
                ),
            ], 422);
        }

        $disk = Storage::disk('local');
        $existingEpisode = Episode::query()
            ->where('season_number', $metadata['season'])
            ->where('episode_number', $metadata['episode'])
            ->first();

        if ($existingEpisode !== null && $disk->exists($existingEpisode->disk_path)) {
            return response()->json([
                'message' => sprintf(
                    'Season %02d Episode %02d already exists. Remove the existing file before replacing it.',
                    $metadata['season'],
                    $metadata['episode'],
                ),
            ], 409);
        }

        $directory = sprintf('friends/Season %02d', $metadata['season']);
        $diskPath = $directory.'/'.$filename;

        if ($disk->exists($diskPath)) {
            return response()->json([
                'message' => 'A file with this name already exists in the private library.',
            ], 409);
        }

        $storedPath = $file->storeAs($directory, $filename, 'local');

        if ($storedPath === false) {
            Log::error('Episode upload could not be saved to private storage.', [
                'filename' => $filename,
                'season' => $metadata['season'],
                'episode' => $metadata['episode'],
            ]);

            return response()->json([
                'message' => 'The episode could not be saved to private storage. Check the server storage permissions and try again.',
            ], 500);
        }

        $subtitlePath = null;
        $subtitleStem = $directory.'/'.pathinfo($filename, PATHINFO_FILENAME);

        foreach (['vtt', 'srt'] as $extension) {
            if ($disk->exists($subtitleStem.'.'.$extension)) {
                $subtitlePath = $subtitleStem.'.'.$extension;

                break;
            }
        }

        $episode = Episode::query()->updateOrCreate(
            [
                'season_number' => $metadata['season'],
                'episode_number' => $metadata['episode'],
            ],
            [
                'title' => $metadata['title'],
                'filename' => $filename,
                'disk_path' => $storedPath,
                'subtitle_path' => $subtitlePath,
                'is_available' => true,
            ],
        );

        $posterPath = $directory.'/'.pathinfo($filename, PATHINFO_FILENAME).'.poster.webp';
        $posterWarning = 'The episode was uploaded, but its cover could not be generated. Check FFmpeg availability and run episode discovery.';
        $ffmpegBinary = $executableFinder->find('ffmpeg');

        if ($ffmpegBinary !== null) {
            $posterError = $posterGenerator->generate(
                $ffmpegBinary,
                $disk->path($storedPath),
                $disk->path($posterPath),
            );

            if ($posterError === null) {
                $posterWarning = null;
            } else {
                Log::warning('Episode cover generation failed after upload.', [
                    'episode_id' => $episode->id,
                    'filename' => $filename,
                    'error' => $posterError,
                ]);
            }
        }

        return response()->json([
            'message' => 'Episode uploaded.',
            'episode' => [
                'season' => $metadata['season'],
                'number' => $metadata['episode'],
                'title' => $metadata['title'],
            ],
            'cover_ready' => $posterWarning === null,
            'warning' => $posterWarning,
        ], 201);
    }
}
