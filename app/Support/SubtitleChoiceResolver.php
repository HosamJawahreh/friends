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
        ?string $requestedChoice,
    ): string {
        $originalLanguage = SubtitleLanguage::normalize($originalLanguage);

        if ($requestedChoice === 'off') {
            return 'off';
        }

        if ($requestedChoice === 'legacy' && $originalLanguage !== null) {
            return 'legacy';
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
            return 'off';
        }

        $preferredLanguage = SubtitleLanguage::normalize($preferredLanguage);
        if ($preferredLanguage !== null) {
            if ($preferredLanguage === $originalLanguage) {
                return 'legacy';
            }

            $preferredTrack = $subtitleTracks->first(
                fn (SubtitleTrack $track): bool => SubtitleLanguage::normalize($track->language) === $preferredLanguage,
            );

            if ($preferredTrack instanceof SubtitleTrack) {
                return 'track-'.$preferredTrack->getKey();
            }
        }

        return $originalLanguage !== null ? 'legacy' : 'off';
    }
}
