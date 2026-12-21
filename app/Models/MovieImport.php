<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'movie_id', 'title', 'source', 'source_url', 'poster_url', 'status', 'error'])]
class MovieImport extends Model {}
