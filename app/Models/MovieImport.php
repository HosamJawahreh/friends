<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'movie_id', 'title', 'source', 'source_url', 'poster_url', 'status', 'error', 'progress_percent', 'downloaded_bytes', 'phase'])]
class MovieImport extends Model
{
    protected function casts(): array
    {
        return ['progress_percent' => 'integer', 'downloaded_bytes' => 'integer'];
    }
}
