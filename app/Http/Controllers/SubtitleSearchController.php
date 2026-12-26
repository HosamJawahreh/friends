<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\SubtitleTrack;
use App\Support\SubtitleSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubtitleSearchController extends Controller
{
    public function searchMovie(Request $request, Movie $movie, SubtitleSearchService $search): JsonResponse
    {
        abort_unless($movie->is_available, 404);
        $language = $request->validate([
            'language' => ['required', 'string', Rule::in(['all', ...array_keys($search->languageOptions())])],
        ])['language'];

        return $this->searchResponse($search->searchMovie($request->user(), $movie, $language));
    }

    public function selectMovie(Request $request, Movie $movie, SubtitleSearchService $search): JsonResponse
    {
        abort_unless($movie->is_available, 404);
        $data = $request->validate([
            'search_id' => ['required', 'uuid'],
            'candidate_index' => ['required', 'integer', 'min:0', 'max:39'],
        ]);
        $track = $search->selectMovie(
            $request->user(),
            $movie,
            $data['search_id'],
            (int) $data['candidate_index'],
        );

        return response()->json($this->trackPayload(
            $track,
            route('movies.subtitle-tracks.show', [$movie, $track]),
            route('movies.subtitle-tracks.download', [$movie, $track]),
            $search,
        ));
    }

    public function searchEpisode(Request $request, Episode $episode, SubtitleSearchService $search): JsonResponse
    {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);
        $language = $request->validate([
            'language' => ['required', 'string', Rule::in(['all', ...array_keys($search->languageOptions())])],
        ])['language'];

        return $this->searchResponse($search->searchEpisode($request->user(), $episode, $language));
    }

    public function selectEpisode(Request $request, Episode $episode, SubtitleSearchService $search): JsonResponse
    {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);
        $data = $request->validate([
            'search_id' => ['required', 'uuid'],
            'candidate_index' => ['required', 'integer', 'min:0', 'max:39'],
        ]);
        $track = $search->selectEpisode(
            $request->user(),
            $episode,
            $data['search_id'],
            (int) $data['candidate_index'],
        );

        return response()->json($this->trackPayload(
            $track,
            route('episodes.subtitle-tracks.show', [$episode, $track]),
            route('episodes.subtitle-tracks.download', [$episode, $track]),
            $search,
        ));
    }

    /**
     * @param array{
     *     status: 'available'|'no_match'|'not_configured'|'unavailable',
     *     search_id: string|null,
     *     partial: bool,
     *     results: list<array{index: int, language: string, language_code: string, label: string, filename: string, provider: string, release_name: string, uploader: ?string}>
     * } $result
     */
    private function searchResponse(array $result): JsonResponse
    {
        if (in_array($result['status'], ['not_configured', 'unavailable'], true)) {
            return response()->json([
                'status' => $result['status'],
                'message' => $result['status'] === 'not_configured'
                    ? 'Subtitle providers are not configured.'
                    : 'Subtitle search is temporarily unavailable. Try again later.',
            ], 503);
        }

        return response()->json($result);
    }

    private function trackPayload(
        SubtitleTrack $track,
        string $playbackUrl,
        string $downloadUrl,
        SubtitleSearchService $search,
    ): array {
        $languageCode = strtolower($track->language);
        $languageName = $track->language_name
            ?: ($search->languageOptions()[$languageCode] ?? strtoupper($languageCode));

        return [
            'track' => [
                'id' => $track->getKey(),
                'language' => $languageCode,
                'language_name' => $languageName,
                'label' => $track->label,
                'release_name' => $track->release_name,
                'uploader' => $track->uploader,
                'format' => strtoupper($track->subtitle_format ?: pathinfo($track->disk_path, PATHINFO_EXTENSION)),
                'validation_status' => $track->validation_status,
                'playback_url' => $playbackUrl,
                'download_url' => $downloadUrl,
            ],
            'message' => 'Subtitle added to this media.',
        ];
    }
}
