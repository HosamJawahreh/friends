<?php

namespace App\Support;

use App\Models\Movie;
use App\Models\MovieImport;

class MovieImportIdentity
{
    public function displayTitle(string $title, string $filename): string
    {
        if (preg_match('/\b(?:19|20)\d{2}\b/u', $title)) {
            return $title;
        }

        if (preg_match('/(?<!\d)((?:19|20)\d{2})(?!\d)/u', $filename, $match)) {
            return trim($title).' ('.$match[1].')';
        }

        return $title;
    }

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
        $stopWords = ['the', 'a', 'an', 'of', 'and'];
        $searchTokens = array_values(array_unique(array_filter(
            explode(' ', $search),
            fn (string $token): bool => $token !== '' && ! in_array($token, $stopWords, true),
        )));
        $movieTokens = array_values(array_unique(array_filter(
            explode(' ', $movie),
            fn (string $token): bool => $token !== '',
        )));

        if ($searchTokens === [] || $movieTokens === []) {
            return false;
        }

        return count(array_intersect($searchTokens, $movieTokens)) / count($searchTokens) >= 0.75;
    }

    public function exists(string $title): bool
    {
        if ($this->existsInMovies($title)) {
            return true;
        }

        $identity = $this->normalize($title);

        foreach (MovieImport::query()->whereIn('status', ['queued', 'starting', 'running', 'publishing', 'complete'])->pluck('title') as $existing) {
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
