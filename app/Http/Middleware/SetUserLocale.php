<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetUserLocale
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale('en');
        $request->session()->put('preferred_locale', 'en');

        $user = $request->user();
        if ($user instanceof User && $user->preferred_locale !== 'en') {
            $user->update([
                'preferred_locale' => 'en',
                'locale_updated_at' => now(),
            ]);
        }

        return $next($request);
    }
}
