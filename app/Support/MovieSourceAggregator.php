<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

class MovieSourceAggregator
{
    public function __construct(
        private MovieSourceRegistry $registry,
        private MovieImportIdentity $identity,
    ) {}

    /** @return array{matches: list<array<string, mixed>>, error: ?string} */
    public function search(string $query): array
    {
        $matches = [];
        $providerFailed = false;
        $providers = $this->registry->providers();

        foreach ($providers as $provider) {
            try {
                $matches = [...$matches, ...$provider->search($query)];
            } catch (Throwable $exception) {
                $providerFailed = true;
                Log::warning('Movie source search provider failed.', [
                    'provider' => $provider->providerId(),
                    'query' => $query,
                    'exception' => $exception::class,
                ]);
            }
        }

        $merged = $this->merge($matches);

        return [
            'matches' => $merged,
            'error' => $merged === [] && ($providerFailed || $providers === [])
                ? 'Movie search could not be completed. Try again later.'
                : null,
        ];
    }

    /** @param list<array<string, mixed>> $matches @return list<array<string, mixed>> */
    private function merge(array $matches): array
    {
        $merged = [];
        $indexes = [];

        foreach ($matches as $match) {
            $title = is_string($match['title'] ?? null) ? trim($match['title']) : '';
            $year = is_numeric($match['year'] ?? null) ? (int) $match['year'] : null;
            $imdbId = is_string($match['imdb_id'] ?? null) ? $match['imdb_id'] : null;
            $key = $imdbId !== null
                ? 'imdb:'.$imdbId
                : 'title:'.$this->identity->normalize($title).'|'.($year ?? '');

            if ($title === '' || $key === 'title:|') {
                continue;
            }

            if (! isset($indexes[$key])) {
                $match['quality_options'] = $this->qualityOptions($match);
                $indexes[$key] = count($merged);
                $merged[] = $match;

                continue;
            }

            $index = $indexes[$key];
            $merged[$index]['quality_options'] = $this->mergeQualityOptions(
                $merged[$index]['quality_options'],
                $this->qualityOptions($match),
            );
            $merged[$index]['metadata_sources'] = array_values(array_unique([
                ...((array) ($merged[$index]['metadata_sources'] ?? [])),
                ...((array) ($match['metadata_sources'] ?? [])),
            ]));
        }

        $downloadableMatches = array_values(array_filter(
            $merged,
            static fn (array $match): bool => is_array($match['quality_options'] ?? null)
                && $match['quality_options'] !== [],
        ));

        return array_values($this->attachFallbackCandidates($downloadableMatches));
    }

    /** @param array<string, mixed> $match @return list<array<string, mixed>> */
    private function qualityOptions(array $match): array
    {
        $provider = is_string($match['provider'] ?? null) ? $match['provider'] : '';
        $sourceUrl = is_string($match['source_url'] ?? null) ? $match['source_url'] : '';
        $originalLanguage = is_string($match['original_language'] ?? null)
            ? strtolower($match['original_language'])
            : null;
        $options = is_array($match['quality_options'] ?? null) ? $match['quality_options'] : [];

        return array_values(array_map(function (array $option) use ($provider, $sourceUrl, $originalLanguage): array {
            $option['provider'] = $provider;
            $option['candidates'] = [[
                'provider' => $provider,
                'source_url' => $sourceUrl,
                'download_page_url' => $option['download_page_url'] ?? null,
                'quality' => $option['quality'] ?? null,
                'original_language' => $originalLanguage,
            ]];

            return $option;
        }, array_filter($options, 'is_array')));
    }

    /** @param list<array<string, mixed>> $existing @param list<array<string, mixed>> $incoming @return list<array<string, mixed>> */
    private function mergeQualityOptions(array $existing, array $incoming): array
    {
        $byQuality = [];
        foreach ($existing as $option) {
            $quality = is_string($option['quality'] ?? null) ? $option['quality'] : '';
            if ($quality !== '') {
                $byQuality[$quality] = $option;
            }
        }

        foreach ($incoming as $option) {
            $quality = is_string($option['quality'] ?? null) ? $option['quality'] : '';
            if ($quality === '') {
                continue;
            }
            if (! isset($byQuality[$quality])) {
                $byQuality[$quality] = $option;

                continue;
            }

            $byQuality[$quality]['candidates'] = [
                ...((array) ($byQuality[$quality]['candidates'] ?? [])),
                ...((array) ($option['candidates'] ?? [])),
            ];
            if (($byQuality[$quality]['displayed_size'] ?? '') === '' && ($option['displayed_size'] ?? '') !== '') {
                $byQuality[$quality]['displayed_size'] = $option['displayed_size'];
            }
        }

        uksort($byQuality, fn (string $left, string $right): int => (int) $right <=> (int) $left);

        return array_values($byQuality);
    }

    /** @param list<array<string, mixed>> $matches @return list<array<string, mixed>> */
    private function attachFallbackCandidates(array $matches): array
    {
        foreach ($matches as &$match) {
            $options = is_array($match['quality_options'] ?? null) ? $match['quality_options'] : [];
            $allCandidates = [];
            foreach ($options as $option) {
                foreach ((array) ($option['candidates'] ?? []) as $candidate) {
                    if (is_array($candidate)) {
                        $allCandidates[] = $candidate;
                    }
                }
            }

            foreach ($options as &$option) {
                $selectedQuality = (int) preg_replace('/\D/', '', (string) ($option['quality'] ?? ''));
                $selectedProvider = is_string($option['provider'] ?? null) ? $option['provider'] : '';
                $candidates = (array) ($option['candidates'] ?? []);
                $fallbackCandidates = [];

                foreach ($allCandidates as $candidate) {
                    $candidateProvider = is_string($candidate['provider'] ?? null) ? $candidate['provider'] : '';
                    $candidateQuality = (int) preg_replace('/\D/', '', (string) ($candidate['quality'] ?? ''));
                    if ($candidateProvider === '' || $candidateProvider === $selectedProvider || $candidateQuality <= 0) {
                        continue;
                    }
                    $fallbackCandidates[] = [
                        ...$candidate,
                        '_distance' => abs($candidateQuality - $selectedQuality),
                    ];
                }

                usort($fallbackCandidates, function (array $left, array $right): int {
                    return ($left['_distance'] <=> $right['_distance'])
                        ?: ($right['quality'] <=> $left['quality']);
                });
                foreach ($fallbackCandidates as $fallbackCandidate) {
                    unset($fallbackCandidate['_distance']);
                    $candidates[] = $fallbackCandidate;
                }
                $option['candidates'] = $this->uniqueCandidates($candidates);
            }
            unset($option);
            $match['quality_options'] = $options;
        }
        unset($match);

        return $matches;
    }

    /** @param list<mixed> $candidates @return list<array<string, mixed>> */
    private function uniqueCandidates(array $candidates): array
    {
        $unique = [];
        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }
            $key = implode('|', [
                (string) ($candidate['provider'] ?? ''),
                (string) ($candidate['quality'] ?? ''),
                (string) ($candidate['source_url'] ?? ''),
                (string) ($candidate['download_page_url'] ?? ''),
            ]);
            $unique[$key] = $candidate;
        }

        return array_values($unique);
    }
}
