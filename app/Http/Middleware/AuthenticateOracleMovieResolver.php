<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateOracleMovieResolver
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure()) {
            return response()->json(['message' => 'HTTPS is required.'], 400);
        }

        $configuredToken = config('movie_imports.oracle_import_token');
        $providedToken = $request->bearerToken();
        if (! is_string($configuredToken) || strlen($configuredToken) < 32
            || ! is_string($providedToken) || ! hash_equals($configuredToken, $providedToken)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
