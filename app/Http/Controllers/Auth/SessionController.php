<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\UserDeviceSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SessionController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request, UserDeviceSessions $deviceSessions): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, true)) {
            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        $request->session()->regenerate();

        $user = $request->user();

        if (! $user instanceof User || ! $deviceSessions->register($user, $request->session()->getId())) {
            Auth::logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => 'This account has reached its device limit. Sign out from another device before signing in here.',
            ]);
        }

        $request->session()->put('user_device_session_registered', true);
        $request->session()->put('user_device_last_activity', now()->timestamp);

        return redirect()->intended(route('home'));
    }

    public function destroy(Request $request, UserDeviceSessions $deviceSessions): RedirectResponse
    {
        $user = $request->user();

        if ($user instanceof User) {
            $deviceSessions->remove($user, $request->session()->getId());
        }

        Auth::logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
