<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User
            && $user->password_change_required
            && ! $request->routeIs(['account.edit', 'account.update', 'logout'])) {
            return redirect()->route('account.edit')
                ->with('status', 'Set a new password before continuing.');
        }

        return $next($request);
    }
}
