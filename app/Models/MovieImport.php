<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'movie_id', 'title', 'description', 'source', 'source_url', 'poster_url', 'status', 'error', 'progress_percent', 'downloaded_bytes', 'total_bytes', 'process_id', 'phase', 'source_metadata', 'idempotency_key'])]
class MovieImport extends Model
{
    #[Scope]
    protected function visibleInRecentDownloads(Builder $query): Builder
    {
        return $query->where('status', '!=', 'complete')
            ->where(function (Builder $query): void {
                $query->whereIn('status', ['queued', 'starting', 'running', 'publishing'])
                    ->orWhereIn('id', self::query()->where('status', '!=', 'complete')->latest()->limit(10)->select('id'));
            });
    }

    protected function casts(): array
    {
        return ['progress_percent' => 'integer', 'downloaded_bytes' => 'integer', 'total_bytes' => 'integer', 'process_id' => 'integer', 'source_metadata' => 'array'];
    }
}
