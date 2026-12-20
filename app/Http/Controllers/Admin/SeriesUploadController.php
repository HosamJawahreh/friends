<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Series;
use App\Support\EpisodeFilename;
use App\Support\PrivatePosterManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File as FileRule;

class SeriesUploadController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255', 'unique:series,title'],
            'description' => ['nullable', 'string', 'max:2000'],
            'season_count' => ['required', 'integer', 'min:1', 'max:99'],
            'poster' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'title.required' => 'Enter a series title.',
            'title.unique' => 'A series with this title is already in your library.',
            'title.max' => 'Series titles must be 255 characters or fewer.',
            'description.max' => 'Series descriptions must be 2,000 characters or fewer.',
            'season_count.required' => 'Enter how many seasons this series has.',
            'season_count.integer' => 'The season count must be a whole number.',
            'season_count.min' => 'A series must have at least one season.',
            'season_count.max' => 'Series can have no more than 99 seasons.',
            'poster.image' => 'Choose a valid image for the series poster.',
            'poster.mimes' => 'Series posters must be JPG, PNG, or WebP images.',
            'poster.extensions' => 'Series posters must use a .jpg, .jpeg, .png, or .webp filename.',
            'poster.max' => 'Series posters must be 10 MB or smaller.',
        ]);

        $slug = $this->uniqueSlug($data['title']);
        $posterPath = null;

        if (isset($data['poster'])) {
            $extension = strtolower($data['poster']->getClientOriginalExtension());
            $posterPath = $data['poster']->storeAs("series/{$slug}", "poster.{$extension}", 'local');

            if ($posterPath === false) {
                Log::error('Series poster could not be saved to private storage.', [
                    'title' => $data['title'],
                ]);

                return back()->withInput()->withErrors([
                    'poster' => 'The series poster could not be saved. Check the server storage permissions and try again.',
                ]);
            }
        }

        Series::query()->create([
            'title' => trim($data['title']),
            'slug' => $slug,
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'poster_path' => $posterPath,
            'season_count' => $data['season_count'],
            'is_available' => true,
        ]);

        return redirect()
            ->route('admin.library.index')
            ->with('status', 'Series added to your library.');
    }

    public function storeEpisode(Request $request, PrivatePosterManager $posterManager): JsonResponse
    {
        $data = $request->validate([
            'series_id' => ['required', 'integer', 'exists:series,id'],
            'season_number' => ['required', 'integer', 'min:1', 'max:99'],
            'episode_number' => ['required', 'integer', 'min:1', 'max:99'],
            'episode' => [
                'required',
                FileRule::types(['mp4'])->max('500mb'),
                'extensions:mp4',
            ],
        ], [
            'series_id.required' => 'Choose the TV series for this episode.',
            'series_id.exists' => 'Choose a series that is still in your library.',
            'season_number.required' => 'Choose the season number for this episode.',
            'season_number.integer' => 'The season number must be a whole number.',
            'season_number.min' => 'Season numbers must be at least 1.',
            'season_number.max' => 'Season numbers cannot be greater than 99.',
            'episode_number.required' => 'Enter the episode number.',
            'episode_number.integer' => 'The episode number must be a whole number.',
            'episode_number.min' => 'Episode numbers must be at least 1.',
            'episode_number.max' => 'Episode numbers cannot be greater than 99.',
            'episode.required' => 'Choose one episode file to upload.',
            'episode.file' => 'The selected episode could not be read as an uploaded file.',
            'episode.max' => 'Each episode must be 500 MB or smaller.',
            'episode.extensions' => 'Episode filenames must use the .mp4 extension.',
            'episode.mimes' => 'Only valid MP4 video content can be uploaded.',
        ]);

        $series = Series::query()->findOrFail($data['series_id']);
        abort_unless($series->is_available, 404);

        if ($series->slug === 'friends') {
            return response()->json([
                'message' => 'Friends episodes are managed by the Friends library scanner.',
            ], 422);
        }

        $seasonNumber = (int) $data['season_number'];
        $episodeNumber = (int) $data['episode_number'];

        if ($seasonNumber > $series->season_count) {
            $message = sprintf('Choose a season between 1 and %d for this series.', $series->season_count);

            return response()->json([
                'message' => $message,
                'errors' => ['season_number' => [$message]],
            ], 422);
        }

        $file = $data['episode'];
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $metadata = EpisodeFilename::parse($filename);

        if (mb_strlen($filename) > 255) {
            return response()->json([
                'message' => 'Episode filenames must be 255 characters or fewer.',
            ], 422);
        }

        $disk = Storage::disk('local');
        $existingEpisode = $series->episodes()
            ->where('season_number', $seasonNumber)
            ->where('episode_number', $episodeNumber)
            ->first();

        if ($existingEpisode !== null && $disk->exists($existingEpisode->disk_path)) {
            return response()->json([
                'message' => sprintf(
                    'Season %02d Episode %02d already exists. Remove the existing file before replacing it.',
                    $seasonNumber,
                    $episodeNumber,
                ),
            ], 409);
        }

        $directory = 'series/'.$series->slug.'/Season '.sprintf('%02d', $seasonNumber);
        $diskPath = $directory.'/'.$filename;

        if ($disk->exists($diskPath)) {
            return response()->json([
                'message' => 'A file with this name already exists in the private library.',
            ], 409);
        }

        $storedPath = $file->storeAs($directory, $filename, 'local');

        if ($storedPath === false) {
            Log::error('Series episode upload could not be saved to private storage.', [
                'series_id' => $series->id,
                'filename' => $filename,
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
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

        $episode = $series->episodes()->updateOrCreate(
            [
                'season_number' => $seasonNumber,
                'episode_number' => $episodeNumber,
            ],
            [
                'title' => $this->episodeTitle($filename, $metadata, $episodeNumber),
                'filename' => $filename,
                'disk_path' => $storedPath,
                'subtitle_path' => $subtitlePath,
                'is_available' => true,
            ],
        );

        $poster = $posterManager->ensure($storedPath, [
            'type' => 'episode',
            'title' => $episode->title,
            'season_number' => $episode->season_number,
            'episode_number' => $episode->episode_number,
        ]);

        if ($poster['error'] !== null) {
            Log::warning('Series episode poster could not be generated after upload.', [
                'episode_id' => $episode->id,
                'series_id' => $series->id,
                'filename' => $filename,
                'error' => $poster['error'],
            ]);
        }

        return response()->json([
            'message' => 'Episode uploaded.',
            'episode' => [
                'series' => $series->title,
                'season' => $seasonNumber,
                'number' => $episodeNumber,
                'title' => $episode->title,
            ],
            'poster_ready' => $poster['path'] !== null,
            'poster_source' => $poster['source'],
            'warning' => $poster['error'],
        ], 201);
    }

    private function uniqueSlug(string $title): string
    {
        $baseSlug = Str::slug($title) ?: 'series';
        $slug = $baseSlug;
        $suffix = 2;

        while (Series::query()->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    /**
     * Use a parsed episode title when present, otherwise fall back to the filename.
     *
     * @param  array{season: int, episode: int, title: string}|null  $metadata
     */
    private function episodeTitle(string $filename, ?array $metadata, int $episodeNumber): string
    {
        if ($metadata !== null) {
            return $metadata['title'] !== "Episode {$metadata['episode']}"
                ? $metadata['title']
                : "Episode {$episodeNumber}";
        }

        $filenameTitle = trim(preg_replace('/[._-]+/', ' ', pathinfo($filename, PATHINFO_FILENAME)) ?? '');

        return $filenameTitle !== '' && ! preg_match('/^Episode \d+$/i', $filenameTitle)
            ? $filenameTitle
            : "Episode {$episodeNumber}";
    }
}
