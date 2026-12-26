<?php

namespace App\Support;

use App\Models\Episode;
use App\Models\Movie;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class MediaSubtitleInspector
{
    private const PLAYABLE_CODECS = [
        'ass',
        'mov_text',
        'srt',
        'ssa',
        'subrip',
        'text',
        'webvtt',
    ];

    public function __construct(
        private PrivateMediaLibrary $mediaLibrary,
        private ExecutableFinder $executableFinder,
    ) {}

    /**
     * @return array{
     *     status: 'available'|'unavailable',
     *     format: ?string,
     *     streams: list<array{index: int, language: ?string, codec: string, title: ?string, playable: bool}>,
     *     burned_in_language: ?string
     * }
     */
    public function inspect(Movie|Episode $media): array
    {
        $path = $this->mediaLibrary->path($media->disk_path);
        $provider = $this->sourceProvider($media);

        if ($path === null || ! is_file($path) || ! is_readable($path)) {
            return $this->unavailable($media, 'The media file is unavailable for subtitle inspection.');
        }

        $size = filesize($path);
        $modifiedAt = filemtime($path);
        $cacheKey = 'media-subtitle-inspection:'.hash('sha256', implode('|', [
            $path,
            (string) $size,
            (string) $modifiedAt,
            $media->filename,
            (string) $provider,
        ]));

        return Cache::remember($cacheKey, now()->addMinutes(10), fn (): array => $this->probe(
            $path,
            $media->filename,
            $provider,
            $media,
        ));
    }

    /**
     * @return array{
     *     status: 'available'|'unavailable',
     *     format: ?string,
     *     streams: list<array{index: int, language: ?string, codec: string, title: ?string, playable: bool}>,
     *     burned_in_language: ?string
     * }
     */
    private function probe(string $path, string $filename, ?string $provider, Movie|Episode $media): array
    {
        $binary = $this->ffprobeBinary();
        if ($binary === null) {
            return $this->unavailable($media, 'FFprobe is unavailable.');
        }

        $process = new Process([
            $binary,
            '-v',
            'error',
            '-show_entries',
            'format=format_name:stream=index,codec_type,codec_name:stream_tags=language,title',
            '-of',
            'json',
            $path,
        ]);
        $process->setTimeout(120);

        try {
            $process->run();
        } catch (ProcessStartFailedException|ProcessSignaledException|ProcessTimedOutException $exception) {
            return $this->unavailable($media, $exception::class);
        }

        $data = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful()
            || ! is_array($data)
            || ! is_array($data['streams'] ?? null)
            || ! is_string($data['format']['format_name'] ?? null)
            || ! collect($data['streams'])->contains(
                fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'video',
            )) {
            return $this->unavailable($media, 'FFprobe did not return valid video stream metadata.');
        }

        $subtitleStreams = [];
        foreach ($data['streams'] as $stream) {
            if (($stream['codec_type'] ?? null) !== 'subtitle'
                || ! is_numeric($stream['index'] ?? null)
                || ! is_string($stream['codec_name'] ?? null)) {
                continue;
            }

            $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
            $title = is_string($tags['title'] ?? null) ? trim($tags['title']) : null;
            $subtitleStreams[] = [
                'index' => (int) $stream['index'],
                'language' => $this->streamLanguage(
                    is_string($tags['language'] ?? null) ? $tags['language'] : null,
                    $title,
                ),
                'codec' => strtolower($stream['codec_name']),
                'title' => $title === '' ? null : $title,
                'playable' => in_array(strtolower($stream['codec_name']), self::PLAYABLE_CODECS, true),
            ];
        }

        $hasUndeterminedLanguage = collect($subtitleStreams)->contains(
            fn (array $stream): bool => $stream['language'] === null,
        );
        $hasArabicStream = collect($subtitleStreams)->contains(
            fn (array $stream): bool => $stream['language'] === 'ar',
        );
        $burnedInLanguage = ! $hasArabicStream && ! $hasUndeterminedLanguage
            ? $this->knownBurnedInLanguage($filename, $provider)
            : null;

        return [
            'status' => 'available',
            'format' => $data['format']['format_name'],
            'streams' => $subtitleStreams,
            'burned_in_language' => $burnedInLanguage,
        ];
    }

    private function ffprobeBinary(): ?string
    {
        $configured = config('services.ffprobe_binary');
        $binary = is_string($configured) && $configured !== ''
            ? $configured
            : $this->executableFinder->find('ffprobe');

        return is_string($binary) && is_file($binary) && is_executable($binary)
            ? $binary
            : null;
    }

    private function sourceProvider(Movie|Episode $media): ?string
    {
        if ($media instanceof Movie) {
            $metadata = $media->source_metadata ?? [];
            $provider = $metadata['selected_provider'] ?? $metadata['provider'] ?? null;

            return is_string($provider) ? strtolower(trim($provider)) : null;
        }

        $media->loadMissing('series');
        $import = $media->series?->imports()->latest('id')->first(['source_url', 'source_metadata']);
        $metadata = $import?->source_metadata ?? [];
        $provider = $metadata['selected_provider'] ?? $metadata['provider'] ?? null;
        if (is_string($provider) && trim($provider) !== '') {
            return strtolower(trim($provider));
        }

        $host = strtolower((string) parse_url((string) $import?->source_url, PHP_URL_HOST));

        return match (true) {
            str_contains($host, 'qfilm') => 'qfilm',
            str_contains($host, 'akwam') => 'akwam',
            str_contains($host, 'filmohub') => 'filmohub',
            default => null,
        };
    }

    private function streamLanguage(?string $languageTag, ?string $title): ?string
    {
        $language = SubtitleLanguage::normalize($languageTag);
        if ($language !== null || $title === null) {
            return $language;
        }

        foreach (SubtitleLanguage::LANGUAGE_NAMES as $code => $name) {
            if (preg_match('/(?:^|[^[:alpha:]])'.preg_quote($name, '/').'(?:$|[^[:alpha:]])/iu', $title) === 1) {
                return $code;
            }
        }

        return null;
    }

    private function knownBurnedInLanguage(string $filename, ?string $provider): ?string
    {
        if (in_array($provider, ['qfilm', 'akwam'], true)) {
            return 'ar';
        }

        return preg_match('/(?:^|[._ -])arabic[._ -](?:subbed|subs?|subtitles?)(?:[._ -]|$)/i', $filename) === 1
            ? 'ar'
            : null;
    }

    /**
     * @return array{
     *     status: 'unavailable',
     *     format: null,
     *     streams: list<array{}>,
     *     burned_in_language: null
     * }
     */
    private function unavailable(Movie|Episode $media, string $reason): array
    {
        Log::warning('Media subtitle tracks could not be verified.', [
            'media_type' => $media instanceof Movie ? 'movie' : 'episode',
            'media_id' => $media->getKey(),
            'reason' => $reason,
        ]);

        return [
            'status' => 'unavailable',
            'format' => null,
            'streams' => [],
            'burned_in_language' => null,
        ];
    }
}
