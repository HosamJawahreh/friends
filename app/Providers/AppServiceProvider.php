<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('manage-users', fn (User $user): bool => (bool) (
            $user->is_admin
            && $user->id === (int) User::query()->where('is_admin', true)->orderBy('id')->value('id')
        ));
        Gate::define('add-movies', fn (User $user): bool => (bool) ($user->is_admin || $user->can_add_movies));
        Gate::define('add-series', fn (User $user): bool => (bool) ($user->is_admin || $user->can_add_series));

        RateLimiter::for('movie-source-search', fn (Request $request): Limit => $this->movieRateLimit($request, 30));
        RateLimiter::for('movie-source-select', fn (Request $request): Limit => $this->movieRateLimit($request, 30));
        RateLimiter::for('movie-import-store', fn (Request $request): Limit => $this->movieRateLimit($request, 30));
        RateLimiter::for('movie-import-status', fn (Request $request): Limit => $this->movieRateLimit($request, 60));
        RateLimiter::for('movie-import-start', fn (Request $request): Limit => $this->movieRateLimit($request, 30));
        RateLimiter::for('movie-import-destroy', fn (Request $request): Limit => $this->movieRateLimit($request, 10));
    }

    private function movieRateLimit(Request $request, int $maxAttempts): Limit
    {
        $user = $request->user();
        $key = $user !== null
            ? 'user:'.$user->getAuthIdentifier()
            : 'ip:'.$request->ip();

        return Limit::perMinute($maxAttempts)->by($key);
    }
}
