<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'movie_id',
    'episode_id',
    'language',
    'label',
    'disk_path',
    'provider',
    'release_name',
    'source_key',
    'language_name',
    'uploader',
    'subtitle_format',
    'validation_status',
    'content_hash',
    'translation_type',
])]
class SubtitleTrack extends Model
{
    public function movie(): BelongsTo
    {
        return $this->belongsTo(Movie::class);
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(Episode::class);
    }
}
