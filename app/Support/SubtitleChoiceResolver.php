<?php

namespace App\Support;

use App\Models\SubtitleTrack;
use Illuminate\Support\Collection;

class SubtitleChoiceResolver
{
    /**
     * @param  Collection<int, SubtitleTrack>  $subtitleTracks
     */
    public function resolve(
        ?string $preferredLanguage,
        Collection $subtitleTracks,
        ?string $originalLanguage,
        ?string $legacyLanguage,
        bool $legacyIsOriginal,
        array $embeddedSubtitleStreams,
        ?string $burnedInLanguage,
        ?string $requestedChoice,
        bool $inspectionAvailable,
    ): string {
        $originalLanguage = SubtitleLanguage::normalize($originalLanguage);
        $legacyLanguage = SubtitleLanguage::normalize($legacyLanguage);
        $burnedInLanguage = SubtitleLanguage::normalize($burnedInLanguage);

        if ($requestedChoice === 'burned-in' && $burnedInLanguage !== null) {
            return 'burned-in';
        }

        if ($requestedChoice === 'off') {
            return $burnedInLanguage !== null
                ? 'burned-in'
                : ($inspectionAvailable ? 'off' : 'unknown');
        }

        if ($requestedChoice === 'unknown' && ! $inspectionAvailable) {
            return 'unknown';
        }

        if ($requestedChoice === 'legacy' && $legacyLanguage !== null) {
            return 'legacy';
        }

        if ($requestedChoice !== null
            && preg_match('/\Aembedded-(\d+)\z/', $requestedChoice, $matches) === 1
            && collect($embeddedSubtitleStreams)->contains(
                fn (array $stream): bool => $stream['playable']
                    && $stream['index'] === (int) $matches[1],
            )) {
            return $requestedChoice;
        }

        if ($requestedChoice !== null
            && preg_match('/\Atrack-([1-9][0-9]*)\z/', $requestedChoice, $matches) === 1
            && $subtitleTracks->contains(
                fn (SubtitleTrack $track): bool => (int) $track->getKey() === (int) $matches[1],
            )) {
            return $requestedChoice;
        }

        $preferredLanguage = strtolower(trim((string) $preferredLanguage));
        if ($preferredLanguage === 'off') {
            return $burnedInLanguage !== null
                ? 'burned-in'
                : ($inspectionAvailable ? 'off' : 'unknown');
        }

        $preferredLanguage = SubtitleLanguage::normalize($preferredLanguage);
        if ($preferredLanguage !== null) {
            if ($preferredLanguage === $burnedInLanguage) {
                return 'burned-in';
            }

            if ($preferredLanguage === $originalLanguage) {
                return 'legacy';
            }

            if ($preferredLanguage === $legacyLanguage) {
                return 'legacy';
            }

            $preferredEmbeddedStream = collect($embeddedSubtitleStreams)->first(
                fn (array $stream): bool => $stream['playable']
                    && $stream['language'] === $preferredLanguage,
            );
            if (is_array($preferredEmbeddedStream)) {
                return 'embedded-'.$preferredEmbeddedStream['index'];
            }

            $preferredTrack = $subtitleTracks->first(
                fn (SubtitleTrack $track): bool => SubtitleLanguage::normalize($track->language) === $preferredLanguage,
            );

            if ($preferredTrack instanceof SubtitleTrack) {
                return 'track-'.$preferredTrack->getKey();
            }
        }

        if ($burnedInLanguage !== null) {
            return 'burned-in';
        }

        if ($legacyIsOriginal && $originalLanguage !== null) {
            return 'legacy';
        }

        if ($legacyLanguage !== null && $legacyIsOriginal) {
            return 'legacy';
        }

        $firstPlayableStream = collect($embeddedSubtitleStreams)->first(
            fn (array $stream): bool => $stream['playable'],
        );
        if (is_array($firstPlayableStream)) {
            return 'embedded-'.$firstPlayableStream['index'];
        }

        if (! $inspectionAvailable) {
            return 'unknown';
        }

        if ($legacyLanguage !== null) {
            return 'off';
        }

        return 'off';
    }
}
