<?php

namespace App\Models;

use Database\Factories\SeriesImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'series_id',
    'title',
    'source_url',
    'status',
    'phase',
    'progress_percent',
    'completed_episodes',
    'total_episodes',
    'current_season_number',
    'current_episode_number',
    'downloaded_bytes',
    'total_bytes',
    'process_id',
    'error',
    'source_metadata',
    'idempotency_key',
])]
class SeriesImport extends Model
{
    /** @use HasFactory<SeriesImportFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'progress_percent' => 'integer',
            'completed_episodes' => 'integer',
            'total_episodes' => 'integer',
            'current_season_number' => 'integer',
            'current_episode_number' => 'integer',
            'downloaded_bytes' => 'integer',
            'total_bytes' => 'integer',
            'process_id' => 'integer',
            'source_metadata' => 'array',
        ];
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SeriesImportItem::class);
    }
}
