<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'movie_id',
    'position_seconds',
    'duration_seconds',
    'completed_at',
])]
class MovieWatchProgress extends Model
{
    protected function casts(): array
    {
        return [
            'position_seconds' => 'float',
            'duration_seconds' => 'float',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function movie(): BelongsTo
    {
        return $this->belongsTo(Movie::class);
    }
}
