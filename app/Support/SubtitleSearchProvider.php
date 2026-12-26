<?php

namespace App\Support;

use Illuminate\Http\Client\Response;
use Throwable;

interface SubtitleSearchProvider
{
    public function code(): string;

    public function name(): string;

    /**
     * @return array{
     *     url: string,
     *     query?: array<string, int|string>,
     *     headers?: array<string, string>,
     *     timeout?: int
     * }|array{status: 'disabled'|'not_configured'|'unavailable'}
     */
    public function prepareSearch(SubtitleSearchQuery $query): array;

    /**
     * @return array{
     *     status: 'available'|'no_match'|'not_configured'|'unavailable',
     *     results: list<array<string, mixed>>,
     *     partial?: bool
     * }
     */
    public function candidatesFromResponse(
        SubtitleSearchQuery $query,
        Response|Throwable $response,
    ): array;

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{contents: string, extension: 'srt'|'vtt'}|null
     */
    public function downloadCandidate(
        array $candidate,
        ?int $seasonNumber,
        ?int $episodeNumber,
    ): ?array;
}
