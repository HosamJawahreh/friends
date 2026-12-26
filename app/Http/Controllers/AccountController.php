<?php

namespace App\Http\Controllers;

use App\Models\UserDeviceSession;
use App\Support\SubtitleSearchService;
use App\Support\UserDeviceSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user();
        $deviceSessions = $user->deviceSessions()
            ->orderByDesc('last_activity_at')
            ->get();

        return view('account.edit', [
            'user' => $user,
            'deviceSessions' => $deviceSessions,
            'currentSessionHash' => hash('sha256', session()->getId()),
            'activeDeviceCount' => $user->deviceSessions()
                ->where('last_activity_at', '>=', now()->subMinutes((int) config('session.lifetime')))
                ->count(),
        ]);
    }

    public function update(Request $request, UserDeviceSessions $deviceSessions): RedirectResponse
    {
        $user = $request->user();
        $passwordChangeRequired = $user->password_change_required;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'current_password' => [
                $passwordChangeRequired ? 'required' : 'nullable',
                'required_with:password',
                'current_password',
            ],
            'password' => [
                $passwordChangeRequired ? 'required' : 'nullable',
                'string',
                'min:6',
                'different:current_password',
                'confirmed',
            ],
        ]);

        $user->name = $data['name'];
        $user->email = strtolower($data['email']);

        $passwordChanged = filled($data['password'] ?? null);

        if ($passwordChanged) {
            $user->password = $data['password'];
            $user->remember_token = Str::random(60);
            $user->password_change_required = false;
        }

        $user->save();

        if ($passwordChanged) {
            $oldSessionId = $request->session()->getId();
            $deviceSessions->removeOtherSessions($user, $oldSessionId);
            Auth::login($user, true);
            $newSessionId = $request->session()->getId();

            if (! $deviceSessions->replaceSessionId($user, $oldSessionId, $newSessionId)) {
                Auth::logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors([
                    'email' => 'Your password was changed, but this device could not be kept signed in. Please sign in again.',
                ]);
            }

            $request->session()->put('user_device_session_registered', true);
            $request->session()->put('user_device_last_activity', now()->timestamp);
        }

        return redirect()->route('account.edit')->with(
            'status',
            $passwordChanged
                ? 'Your password was changed. Other devices have been signed out.'
                : 'Your account details were updated.',
        );
    }

    public function updateSubtitlePreference(Request $request, SubtitleSearchService $subtitleSearch): JsonResponse
    {
        $data = $request->validate([
            'language' => ['required', 'string', Rule::in(['off', ...array_keys($subtitleSearch->languageOptions())])],
        ]);

        $user = $request->user();
        $user->preferred_subtitle_language = $data['language'];
        $user->save();

        return response()->json([
            'status' => 'saved',
            'preferred_subtitle_language' => $user->preferred_subtitle_language,
        ]);
    }

    public function destroyDevice(Request $request, UserDeviceSession $device, UserDeviceSessions $deviceSessions): RedirectResponse
    {
        $user = $request->user();
        abort_unless($device->user_id === $user->id, 404);
        abort_if(hash('sha256', $request->session()->getId()) === $device->session_id_hash, 409);

        $deviceSessions->removeById($user, (int) $device->getKey());

        return redirect()->route('account.edit')->with('status', 'That signed-in device has been signed out.');
    }
}
