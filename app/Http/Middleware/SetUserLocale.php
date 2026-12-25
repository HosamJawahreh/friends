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
        $supported = ['en', 'ar'];
        $user = $request->user();
        $locale = $user instanceof User
            ? $user->preferred_locale
            : $request->session()->get('preferred_locale');

        if (! is_string($locale) || ! in_array($locale, $supported, true)) {
            $locale = 'en';
        }

        app()->setLocale($locale);
        $request->session()->put('preferred_locale', $locale);

        return $next($request);
    }
}
