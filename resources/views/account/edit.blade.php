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
                <h1>{{ app()->getLocale() === 'ar' ? 'حسابك.' : 'Your account.' }}</h1>
                <p>{{ __('Update your details, keep your sign-in secure, and manage your signed-in devices.') }}</p>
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
                <div class="eyebrow">{{ __('Language') }}</div>
                <h2>{{ __('Choose language') }}</h2>
                <form method="POST" action="{{ route('locale.update') }}" class="language-settings-form">
                    @csrf
                    <label class="language-option @if(app()->getLocale() === 'ar') is-active @endif">
                        <input type="radio" name="locale" value="ar" @checked(app()->getLocale() === 'ar')>
                        <strong>العربية</strong>
                        <span>{{ __('Arabic') }}</span>
                    </label>
                    <label class="language-option @if(app()->getLocale() === 'en') is-active @endif">
                        <input type="radio" name="locale" value="en" @checked(app()->getLocale() === 'en')>
                        <strong>English</strong>
                        <span>{{ __('English') }}</span>
                    </label>
                    <button class="button button-primary" type="submit">{{ __('Save') }}</button>
                </form>
            </section>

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
                    <p>Your device allowance is managed by an administrator. Sign out an older device to allow another sign-in.</p>
                </div>
            </section>

            <section class="admin-panel">
                <div class="account-list-heading">
                    <div>
                        <div class="eyebrow">SIGNED-IN DEVICES</div>
                        <h2>Manage devices <span>{{ $activeDeviceCount }}/{{ $user->device_limit }}</span></h2>
                    </div>
                </div>
                <p class="admin-panel-copy">Remove an older device to free a sign-in slot. Your current browser cannot be removed from this page.</p>

                @if ($deviceSessions->isNotEmpty())
                    <div class="device-session-list" aria-label="Signed-in devices">
                        @foreach ($deviceSessions as $device)
                            @php($isCurrentDevice = $device->session_id_hash === $currentSessionHash)
                            <article class="device-session-row">
                                <div class="device-session-icon" aria-hidden="true">⌁</div>
                                <div class="device-session-copy">
                                    <strong>{{ $isCurrentDevice ? 'This browser' : 'Signed-in browser' }}</strong>
                                    <span>Last active {{ $device->last_activity_at->diffForHumans() }}</span>
                                </div>
                                @if ($isCurrentDevice)
                                    <span class="device-session-current">CURRENT</span>
                                @else
                                    <form method="POST" action="{{ route('account.devices.destroy', $device) }}" onsubmit="return confirm('Sign out this device?')">
                                    @csrf
                                    @method('DELETE')
                                        <button class="text-button account-delete" type="submit">Sign out</button>
                                </form>
                                @endif
                            </article>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>
    </div>
@endsection
