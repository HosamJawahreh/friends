<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\UserDeviceSessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserDeviceSession
{
    public function __construct(private UserDeviceSessions $deviceSessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $lastActivity = (int) $request->session()->get('user_device_last_activity', 0);

        if ($lastActivity <= now()->subMinutes(5)->timestamp) {
            $sessionId = $request->session()->getId();
            $registered = (bool) $request->session()->get('user_device_session_registered', false);
            $allowed = $registered
                ? $this->deviceSessions->refresh($user, $sessionId)
                : $this->deviceSessions->register($user, $sessionId);

            if (! $allowed) {
                Auth::logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors([
                    'email' => 'This account has reached its device limit. Sign out from another device before signing in here.',
                ]);
            }

            $request->session()->put('user_device_session_registered', true);
            $request->session()->put('user_device_last_activity', now()->timestamp);
        }

        return $next($request);
    }
}
