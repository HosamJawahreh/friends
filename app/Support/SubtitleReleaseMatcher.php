<?php

namespace App\Support;

class SubtitleReleaseMatcher
{
    private const FEATURE_GROUPS = [
        'resolution' => [
            '2160p' => ['2160p', '4k', 'uhd'],
            '1080p' => ['1080p'],
            '1080i' => ['1080i'],
            '720p' => ['720p'],
            '576p' => ['576p'],
            '480p' => ['480p'],
            '360p' => ['360p'],
        ],
        'source' => [
            'bluray' => ['bluray', 'brrip', 'bdrip'],
            'web' => ['webdl', 'webrip'],
            'hdtv' => ['hdtv', 'pdtv'],
            'dvd' => ['dvdrip', 'dvdr'],
        ],
        'codec' => [
            'h264' => ['x264', 'h264', 'avc'],
            'h265' => ['x265', 'h265', 'hevc'],
        ],
    ];

    public function hasFeatures(?string $release): bool
    {
        return is_string($release)
            && trim($release) !== ''
            && $this->features($release) !== [];
    }

    public function matches(?string $videoRelease, ?string $subtitleRelease): bool
    {
        if (! is_string($videoRelease) || trim($videoRelease) === ''
            || ! is_string($subtitleRelease) || trim($subtitleRelease) === ''
            || $this->conflicts($videoRelease, $subtitleRelease)) {
            return false;
        }

        $videoFeatures = $this->features($videoRelease);
        $subtitleFeatures = $this->features($subtitleRelease);

        if ($videoFeatures === [] || $subtitleFeatures === []) {
            return false;
        }

        foreach ($videoFeatures as $featureGroup => $feature) {
            if (($subtitleFeatures[$featureGroup] ?? null) === $feature) {
                return true;
            }
        }

        return false;
    }

    public function conflicts(?string $videoRelease, ?string $subtitleRelease): bool
    {
        if (! is_string($videoRelease) || trim($videoRelease) === ''
            || ! is_string($subtitleRelease) || trim($subtitleRelease) === '') {
            return false;
        }

        $videoFeatures = $this->features($videoRelease);
        $subtitleFeatures = $this->features($subtitleRelease);

        foreach ($videoFeatures as $featureGroup => $videoFeature) {
            $subtitleFeature = $subtitleFeatures[$featureGroup] ?? null;
            if ($subtitleFeature !== null && $subtitleFeature !== $videoFeature) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function features(string $release): array
    {
        $normalizedRelease = preg_replace('/[^a-z0-9]+/i', '', mb_strtolower($release)) ?? mb_strtolower($release);
        $features = [];

        foreach (self::FEATURE_GROUPS as $featureGroup => $featureValues) {
            foreach ($featureValues as $feature => $tokens) {
                foreach ($tokens as $token) {
                    if (str_contains($normalizedRelease, $token)) {
                        $features[$featureGroup] = $feature;

                        break 2;
                    }
                }
            }
        }

        return $features;
    }
}
