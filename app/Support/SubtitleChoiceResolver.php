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
        bool $legacyArabicAvailable,
        bool $defaultToArabic,
        ?string $requestedChoice,
    ): string {
        if ($requestedChoice === 'off') {
            return 'off';
        }

        if ($requestedChoice === 'legacy' && $legacyArabicAvailable) {
            return 'legacy';
        }

        if ($requestedChoice !== null
            && preg_match('/\Atrack-([1-9][0-9]*)\z/', $requestedChoice, $matches) === 1
            && $subtitleTracks->contains(
                fn (SubtitleTrack $track): bool => (int) $track->getKey() === (int) $matches[1],
            )) {
            return $requestedChoice;
        }

        $preferredLanguage = strtolower((string) $preferredLanguage);

        if ($preferredLanguage === 'off') {
            return 'off';
        }

        if ($preferredLanguage !== '') {
            if ($preferredLanguage === 'ar' && $legacyArabicAvailable) {
                return 'legacy';
            }

            $preferredTrack = $subtitleTracks->first(
                fn (SubtitleTrack $track): bool => strtolower($track->language) === $preferredLanguage,
            );

            if ($preferredTrack instanceof SubtitleTrack) {
                return 'track-'.$preferredTrack->getKey();
            }
        }

        return $defaultToArabic && $legacyArabicAvailable ? 'legacy' : 'off';
    }
}
