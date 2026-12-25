<?php

namespace App\Models;

use Database\Factories\SeriesImportItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'series_import_id',
    'season_number',
    'episode_number',
    'title',
    'status',
    'phase',
    'progress_percent',
    'downloaded_bytes',
    'total_bytes',
    'subtitle_status',
    'error',
    'source_metadata',
])]
class SeriesImportItem extends Model
{
    /** @use HasFactory<SeriesImportItemFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'season_number' => 'integer',
            'episode_number' => 'integer',
            'progress_percent' => 'integer',
            'downloaded_bytes' => 'integer',
            'total_bytes' => 'integer',
            'source_metadata' => 'array',
        ];
    }

    public function seriesImport(): BelongsTo
    {
        return $this->belongsTo(SeriesImport::class);
    }
}
