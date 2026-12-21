<?php

namespace App\Support;

use App\Models\Movie;
use App\Models\MovieImport;

class MovieImportIdentity
{
    public function normalize(string $title): string
    {
        $title = mb_strtolower($title);
        $title = preg_replace('/\b(19|20)\d{2}\b/u', ' ', $title);
        $title = preg_replace('/\b(film|movie|مترجم|فيلم)\b/u', ' ', $title);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title));
    }

    public function matchesSearch(string $title, string $query): bool
    {
        $movie = $this->normalize($title);
        $search = $this->normalize($query);

        return $search !== '' && ($movie === $search || str_starts_with($movie, $search.' '));
    }

    public function exists(string $title): bool
    {
        if ($this->existsInMovies($title)) {
            return true;
        }

        $identity = $this->normalize($title);

        foreach (MovieImport::query()->whereIn('status', ['queued', 'running', 'complete'])->pluck('title') as $existing) {
            if ($this->normalize($existing) === $identity) {
                return true;
            }
        }

        return false;
    }

    public function existsInMovies(string $title): bool
    {
        $identity = $this->normalize($title);

        if ($identity === '') {
            return false;
        }

        foreach (Movie::query()->pluck('title') as $existing) {
            if ($this->normalize($existing) === $identity) {
                return true;
            }
        }

        return false;
    }
}
