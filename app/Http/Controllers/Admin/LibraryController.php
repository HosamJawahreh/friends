<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;

class LibraryController extends Controller
{
    public function index(): View
    {
        return view('admin.library.index', [
            'series' => Series::query()
                ->withCount(['episodes as available_episodes_count' => fn (Builder $query) => $query->where('is_available', true)])
                ->orderBy('title')
                ->get(),
            'movies' => Movie::query()
                ->where('is_available', true)
                ->orderByDesc('created_at')
                ->paginate(12),
        ]);
    }
}
