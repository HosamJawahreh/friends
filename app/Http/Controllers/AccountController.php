<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user();
        $children = $user->children()
            ->orderBy('name')
            ->get(['id', 'parent_user_id', 'name', 'email', 'created_at']);

        return view('account.edit', [
            'user' => $user,
            'children' => $children,
            'childAccountsUsed' => $children->count(),
            'remainingChildAccounts' => max(0, $user->child_account_limit - $children->count()),
            'activeDeviceCount' => $user->deviceSessions()
                ->where('last_activity_at', '>=', now()->subMinutes((int) config('session.lifetime')))
                ->count(),
        ]);
    }

    public function update(Request $request): RedirectResponse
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

        if (filled($data['password'] ?? null)) {
            $user->password = $data['password'];
            $user->remember_token = Str::random(60);
            $user->password_change_required = false;
        }

        $user->save();

        return redirect()->route('account.edit')->with('status', 'Your account details were updated.');
    }

    public function storeChild(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $parent = $request->user();

        DB::transaction(function () use ($parent, $data): void {
            $lockedParent = User::query()->lockForUpdate()->findOrFail($parent->id);
            $childCount = User::query()->where('parent_user_id', $lockedParent->id)->count();

            if ($childCount >= $lockedParent->child_account_limit) {
                throw ValidationException::withMessages([
                    'account_limit' => 'You have reached the number of accounts allowed for your account.',
                ]);
            }

            User::query()->create([
                'name' => $data['name'],
                'email' => strtolower($data['email']),
                'password' => $data['password'],
                'is_admin' => false,
                'parent_user_id' => $lockedParent->id,
                'device_limit' => 1,
                'child_account_limit' => 0,
                'password_change_required' => true,
            ]);
        });

        return redirect()->route('account.edit')->with('status', 'The account was created.');
    }

    public function destroyChild(Request $request, User $child): RedirectResponse
    {
        abort_unless($child->parent_user_id === $request->user()->id, 404);

        $child->delete();

        return redirect()->route('account.edit')->with('status', 'The account was removed.');
    }
}
