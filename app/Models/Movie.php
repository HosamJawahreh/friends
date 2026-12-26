<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'title',
    'description',
    'filename',
    'disk_path',
    'poster_path',
    'subtitle_path',
    'subtitle_language',
    'file_size_bytes',
    'is_available',
    'upload_id',
    'public_stream_token',
    'public_stream_path',
    'source_metadata',
])]
class Movie extends Model
{
    protected function casts(): array
    {
        return [
            'file_size_bytes' => 'integer',
            'is_available' => 'boolean',
            'source_metadata' => 'array',
        ];
    }

    public function watchProgress(): HasMany
    {
        return $this->hasMany(MovieWatchProgress::class);
    }

    public function favoritedByUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'movie_favorites')
            ->withTimestamps();
    }

    public function subtitleTracks(): HasMany
    {
        return $this->hasMany(SubtitleTrack::class);
    }
}
