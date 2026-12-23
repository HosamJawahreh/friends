<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class EnsureSingleMovieSearch
{
    private const BUSY_MESSAGE = 'يوجد بحث آخر قيد التنفيذ حالياً. يرجى الانتظار حتى اكتماله.';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->filled('task_id')) {
            return $next($request);
        }

        $leaseSeconds = (int) config('movie_imports.search_lock_seconds', 360);
        $lock = Cache::lock('movie-source:active-search', $leaseSeconds);

        if (! $lock->get()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => self::BUSY_MESSAGE], 409)
                    ->header('Cache-Control', 'no-store, private');
            }

            return response()
                ->view('admin.library.movie-search-busy', ['message' => self::BUSY_MESSAGE], 409)
                ->header('Cache-Control', 'no-store, private');
        }

        try {
            return $next($request);
        } finally {
            $lock->release();
        }
    }
}
