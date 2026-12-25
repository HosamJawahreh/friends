<?php

namespace App\Support;

class MovieSourceRegistry
{
    public function __construct(
        private QFilmProvider $qfilm,
        private AkwamProvider $akwam,
        private FilmohubMovieProvider $filmohub,
    ) {}

    /** @return list<MovieSourceProvider> */
    public function providers(): array
    {
        $providers = [];
        if ((bool) config('movie_imports.providers.qfilm_enabled', true)) {
            $providers[] = $this->qfilm;
        }
        if ((bool) config('movie_imports.providers.akwam_enabled', true)) {
            $providers[] = $this->akwam;
        }
        if ((bool) config('movie_imports.providers.filmohub_enabled', true)) {
            $providers[] = $this->filmohub;
        }

        return $providers;
    }

    public function provider(string $providerId): ?MovieSourceProvider
    {
        foreach ($this->providers() as $provider) {
            if ($provider->providerId() === $providerId) {
                return $provider;
            }
        }

        return null;
    }

    public function supports(string $providerId): bool
    {
        return $this->provider($providerId) !== null;
    }

    /** @return list<string> */
    public function providerIds(): array
    {
        return array_map(fn (MovieSourceProvider $provider): string => $provider->providerId(), $this->providers());
    }
}
