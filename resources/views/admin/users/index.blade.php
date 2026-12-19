@extends('layouts.app')

@section('title', 'Manage accounts')

@section('content')
    <div class="page-shell admin-page">
        <div class="admin-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE HOUSEHOLD</div>
                <h1>Manage <em>accounts.</em></h1>
                <p>Add trusted people to your private library and choose who can manage access.</p>
            </div>
            <a class="button button-secondary" href="{{ route('home') }}">Back to library <span aria-hidden="true">←</span></a>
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

        <div class="admin-grid">
            <section class="admin-panel">
                <div class="eyebrow">INVITE SOMEONE IN</div>
                <h2>Create an account</h2>
                <p class="admin-panel-copy">Accounts are private and can only be created by an administrator. Passwords must be at least 12 characters.</p>
                <form method="POST" action="{{ route('admin.users.store') }}" class="admin-form">
                    @csrf
                    <label for="new-name">Name</label>
                    <input id="new-name" name="name" value="{{ old('name') }}" autocomplete="name" required>

                    <label for="new-email">Email address</label>
                    <input id="new-email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required>

                    <label for="new-password">Temporary password</label>
                    <input id="new-password" name="password" type="password" minlength="12" autocomplete="new-password" required>

                    <label for="new-password-confirmation">Confirm password</label>
                    <input id="new-password-confirmation" name="password_confirmation" type="password" minlength="12" autocomplete="new-password" required>

                    <label class="admin-checkbox">
                        <input type="checkbox" name="is_admin" value="1" @checked(old('is_admin'))>
                        <span>Allow this person to manage accounts</span>
                    </label>

                    <button class="button button-primary button-wide" type="submit">Create account <span aria-hidden="true">→</span></button>
                </form>
            </section>

            <section class="admin-panel account-list-panel">
                <div class="account-list-heading">
                    <div>
                        <div class="eyebrow">YOUR PRIVATE CIRCLE</div>
                        <h2>Accounts <span>{{ $users->count() }}</span></h2>
                    </div>
                </div>
                <div class="account-list">
                    @foreach ($users as $user)
                        <article class="account-row">
                            <div class="account-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</div>
                            <form method="POST" action="{{ route('admin.users.update', $user) }}" class="account-edit-form">
                                @csrf
                                @method('PATCH')
                                <div class="account-edit-fields">
                                    <label class="sr-only" for="name-{{ $user->id }}">Name</label>
                                    <input id="name-{{ $user->id }}" name="name" value="{{ $user->name }}" required>
                                    <label class="sr-only" for="email-{{ $user->id }}">Email address</label>
                                    <input id="email-{{ $user->id }}" name="email" type="email" value="{{ $user->email }}" required>
                                </div>
                                <div class="account-row-actions">
                                    <input type="hidden" name="is_admin" value="{{ $user->is_admin ? '1' : '0' }}">
                                    <label class="admin-checkbox account-role">
                                        <input type="checkbox" name="is_admin" value="1" @checked($user->is_admin) @disabled($user->is(auth()->user()))>
                                        <span>{{ $user->is_admin ? 'Administrator' : 'Member' }}</span>
                                    </label>
                                    <button class="text-button account-save" type="submit">Save changes</button>
                                </div>
                            </form>
                            @if (! $user->is(auth()->user()))
                                <form method="POST" action="{{ route('admin.users.destroy', $user) }}" onsubmit="return confirm('Remove this account? Its viewing history will also be deleted.')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="text-button account-delete" type="submit">Remove</button>
                                </form>
                            @else
                                <span class="you-label">YOU</span>
                            @endif
                        </article>
                    @endforeach
                </div>
            </section>
        </div>
    </div>
@endsection
