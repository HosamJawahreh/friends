<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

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
                ->with('parent:id,name')
                ->withCount([
                    'children',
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
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'can_add_movies' => ['sometimes', 'boolean'],
            'is_admin' => ['sometimes', 'boolean'],
            'device_limit' => ['sometimes', 'required', 'integer', 'between:1,100'],
            'child_account_limit' => ['sometimes', 'required', 'integer', 'between:0,100'],
        ]);

        User::query()->create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => $data['password'],
            'is_admin' => (bool) ($data['is_admin'] ?? false),
            'device_limit' => (int) ($data['device_limit'] ?? 1),
            'child_account_limit' => (int) ($data['child_account_limit'] ?? 0),
            'can_add_movies' => (bool) ($data['can_add_movies'] ?? false),
            'password_change_required' => true,
        ]);

        return redirect()->route('admin.users.index')->with('status', 'Account created.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'is_admin' => ['required', 'boolean'],
            'device_limit' => ['sometimes', 'required', 'integer', 'between:1,100'],
            'child_account_limit' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'password' => ['nullable', 'string', 'min:6', 'confirmed'],
            'can_add_movies' => ['required', 'boolean'],
        ]);

        if ($user->is($request->user()) && ! $data['is_admin']) {
            return back()->withErrors(['is_admin' => 'You cannot remove your own administrator access.']);
        }

        if ($user->is_admin && ! $data['is_admin'] && User::query()->where('is_admin', true)->count() <= 1) {
            return back()->withErrors(['is_admin' => 'The last administrator cannot be demoted.']);
        }

        $user->fill([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'is_admin' => (bool) $data['is_admin'],
            'device_limit' => (int) ($data['device_limit'] ?? $user->device_limit),
            'child_account_limit' => (int) ($data['child_account_limit'] ?? $user->child_account_limit),
            'can_add_movies' => (bool) $data['can_add_movies'],
        ]);

        if (filled($data['password'] ?? null)) {
            $user->password = $data['password'];
            $user->remember_token = Str::random(60);
            $user->password_change_required = true;
        }

        $user->save();

        return redirect()->route('admin.users.index')->with('status', 'Account updated.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->withErrors(['account' => 'You cannot delete your own account.']);
        }

        if ($user->is_admin && User::query()->where('is_admin', true)->count() <= 1) {
            return back()->withErrors(['account' => 'The last administrator cannot be deleted.']);
        }

        $user->delete();

        return redirect()->route('admin.users.index')->with('status', 'Account deleted.');
    }
}
