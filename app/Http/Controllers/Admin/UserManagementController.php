<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\AccountWelcome;
use App\Support\UserDeviceSessions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class UserManagementController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($filters['q'] ?? '');

        return view('admin.users.index', [
            'users' => User::query()
                ->withCount([
                    'deviceSessions as active_devices_count' => fn (Builder $query) => $query
                        ->where('last_activity_at', '>=', now()->subMinutes((int) config('session.lifetime'))),
                ])
                ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                }))
                ->orderBy('name')
                ->orderBy('id')
                ->simplePaginate(24)
                ->withQueryString(),
            'search' => $search,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'device_limit' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ]);

        $user = User::query()->create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => Str::random(64),
            'is_admin' => false,
            'device_limit' => (int) ($data['device_limit'] ?? 3),
            'can_add_movies' => true,
            'can_add_series' => true,
            'password_change_required' => true,
        ]);

        try {
            $this->sendWelcomeInvite($user);
        } catch (Throwable $exception) {
            Log::error('A new-user welcome email could not be sent.', [
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
                'message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            return redirect()->route('admin.users.index')
                ->withErrors(['invite' => 'The account was created, but the welcome email could not be sent. Use “Resend setup email” for this account after checking mail settings.']);
        }

        return redirect()->route('admin.users.index')
            ->with('status', 'Account created. The welcome email was sent.');
    }

    public function invite(User $user): RedirectResponse
    {
        abort_unless(! $user->is_admin && $user->password_change_required, 404);

        try {
            $this->sendWelcomeInvite($user);
        } catch (Throwable $exception) {
            Log::error('A new-user welcome email could not be resent.', [
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
                'message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            return redirect()->route('admin.users.index')
                ->withErrors(['invite' => 'The setup email could not be sent. Check the mail configuration and try again.']);
        }

        return redirect()->route('admin.users.index')
            ->with('status', 'The password setup email was sent.');
    }

    public function update(Request $request, User $user, UserDeviceSessions $deviceSessions): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'device_limit' => ['sometimes', 'required', 'integer', 'between:1,100'],
            'password' => ['nullable', 'string', 'min:6', 'confirmed'],
        ]);

        $user->fill([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'device_limit' => (int) ($data['device_limit'] ?? $user->device_limit),
            'can_add_movies' => true,
            'can_add_series' => true,
        ]);

        $passwordChanged = filled($data['password'] ?? null);

        if ($passwordChanged) {
            $user->password = $data['password'];
            $user->remember_token = Str::random(60);
            $user->password_change_required = true;
        }

        $user->save();

        if ($passwordChanged) {
            if ($user->is($request->user())) {
                $oldSessionId = $request->session()->getId();
                $deviceSessions->removeOtherSessions($user, $oldSessionId);
                Auth::login($user, true);
                $newSessionId = $request->session()->getId();

                if (! $deviceSessions->replaceSessionId($user, $oldSessionId, $newSessionId)) {
                    Auth::logoutCurrentDevice();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    return redirect()->route('login')->withErrors([
                        'email' => 'The password was changed, but this device could not be kept signed in. Please sign in again.',
                    ]);
                }

                $request->session()->put('user_device_session_registered', true);
                $request->session()->put('user_device_last_activity', now()->timestamp);
            } else {
                $deviceSessions->removeAll($user);
            }
        }

        return redirect()->route('admin.users.index')->with(
            'status',
            $passwordChanged
                ? 'Account updated. Other signed-in devices were signed out.'
                : 'Account updated.',
        );
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return redirect()->route('admin.users.index')
                ->withErrors(['account' => 'You cannot delete your own account.']);
        }

        if ($user->is_admin && User::query()->where('is_admin', true)->count() <= 1) {
            return redirect()->route('admin.users.index')->withErrors(['account' => 'The main administrator cannot be deleted.']);
        }

        $user->delete();

        return redirect()->route('admin.users.index')->with('status', 'Account deleted.');
    }

    private function sendWelcomeInvite(User $user): void
    {
        $token = Password::broker()->createToken($user);
        $passwordSetupUrl = route('password.reset', [
            'token' => $token,
            'email' => $user->email,
        ]);

        $user->notify(new AccountWelcome(
            $user->name,
            $user->email,
            $passwordSetupUrl,
            route('login'),
        ));
    }
}
