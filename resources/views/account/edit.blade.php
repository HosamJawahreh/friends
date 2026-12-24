<div>
    <!-- It always seems impossible until it is done. - Nelson Mandela -->
</div>
@extends('layouts.app')

@section('title', 'Your account')

@section('content')
    <div class="page-shell admin-page account-page">
        <div class="admin-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> YOUR PRIVATE ACCOUNT</div>
                <h1>Your <em>account.</em></h1>
                <p>Update your details, keep your sign-in secure, and manage the accounts you are allowed to create.</p>
            </div>
            <div class="account-page-actions">
                @can('manage-users')
                    <a class="button button-secondary" href="{{ route('admin.users.index') }}">Manage all accounts <span aria-hidden="true">→</span></a>
                @endcan
                <a class="button button-secondary" href="{{ route('home') }}">Back to library <span aria-hidden="true">←</span></a>
            </div>
        </div>

        @if (session('status'))
            <div class="admin-notice" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="admin-errors" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <div class="account-settings-grid">
            <section class="admin-panel">
                <div class="eyebrow">PERSONAL DETAILS</div>
                <h2>Profile & password</h2>
                <p class="admin-panel-copy">Your email is used to sign in. To change your password, confirm your current one first.</p>

                <form method="POST" action="{{ route('account.update') }}" class="admin-form">
                    @csrf
                    @method('PATCH')

                    <label for="profile-name">Name</label>
                    <input id="profile-name" name="name" value="{{ old('name', $user->name) }}" autocomplete="name" required>

                    <label for="profile-email">Email address</label>
                    <input id="profile-email" name="email" type="email" value="{{ old('email', $user->email) }}" autocomplete="email" required>

                    @if ($user->password_change_required)
                        <div class="admin-notice" role="status">Set a new password now to continue using your account.</div>
                    @endif

                    <label for="profile-current-password">Current password <span>(needed to change password)</span></label>
                    <input id="profile-current-password" name="current_password" type="password" autocomplete="current-password" @required($user->password_change_required)>

                    <label for="profile-password">New password <span>(leave blank to keep it)</span></label>
                    <input id="profile-password" name="password" type="password" minlength="6" autocomplete="new-password" @required($user->password_change_required)>

                    <label for="profile-password-confirmation">Confirm new password</label>
                    <input id="profile-password-confirmation" name="password_confirmation" type="password" minlength="6" autocomplete="new-password" @required($user->password_change_required)>

                    <button class="button button-primary button-wide account-form-submit" type="submit">Save my details <span aria-hidden="true">→</span></button>
                </form>

                <div class="account-limit-summary">
                    <span class="eyebrow">DEVICE ACCESS</span>
                    <strong>{{ $activeDeviceCount }} of {{ $user->device_limit }} allowed devices in use</strong>
                    <p>Your device allowance is managed by an administrator. A separate signed-in browser counts as a device.</p>
                </div>
            </section>

            <section class="admin-panel">
                <div class="account-list-heading">
                    <div>
                        <div class="eyebrow">PEOPLE YOU INVITE</div>
                        <h2>Accounts you can create <span>{{ $childAccountsUsed }}/{{ $user->child_account_limit }}</span></h2>
                    </div>
                </div>
                <p class="admin-panel-copy">Each new account gets one device by default. Only you and an administrator can manage the accounts connected to you.</p>

                @if ($remainingChildAccounts > 0)
                    <form method="POST" action="{{ route('account.children.store') }}" class="admin-form child-account-form">
                        @csrf
                        <label for="child-name">Name</label>
                        <input id="child-name" name="name" value="{{ old('name') }}" autocomplete="name" required>

                        <label for="child-email">Email address</label>
                        <input id="child-email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required>

                        <label for="child-password">Password</label>
                        <input id="child-password" name="password" type="password" minlength="6" autocomplete="new-password" required>

                        <label for="child-password-confirmation">Confirm password</label>
                        <input id="child-password-confirmation" name="password_confirmation" type="password" minlength="6" autocomplete="new-password" required>

                        <button class="button button-primary button-wide account-form-submit" type="submit">Create account <span aria-hidden="true">→</span></button>
                    </form>
                @else
                    <div class="account-quota-notice" role="status">
                        <strong>{{ $user->child_account_limit === 0 ? 'Account creation is not enabled yet.' : 'You have used all your account slots.' }}</strong>
                        <p>{{ $user->child_account_limit === 0
                            ? 'An administrator can grant you an account-creation allowance.'
                            : 'Remove one of your accounts or ask an administrator to increase your allowance.' }}</p>
                    </div>
                @endif

                @if ($children->isNotEmpty())
                    <div class="child-account-list" aria-label="Accounts you created">
                        @foreach ($children as $child)
                            <article class="child-account-row">
                                <div class="account-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($child->name, 0, 1)) }}</div>
                                <div class="child-account-identity">
                                    <strong>{{ $child->name }}</strong>
                                    <span>{{ $child->email }}</span>
                                </div>
                                <form method="POST" action="{{ route('account.children.destroy', $child) }}" onsubmit="return confirm('Remove this account? Its viewing history will also be deleted.')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="text-button account-delete" type="submit">Remove</button>
                                </form>
                            </article>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>
    </div>
@endsection
