@extends('layouts.app')

@section('title', 'Manage accounts')

@section('content')
    <div class="page-shell admin-page">
        <div class="admin-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE HOUSEHOLD</div>
                <h1>Manage <em>accounts.</em></h1>
                <p>Create accounts, set device and account-creation allowances, and securely reset passwords.</p>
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
                <p class="admin-panel-copy">New accounts start with one device and must choose a new password on first login. Passwords must be at least 6 characters.</p>

                <form method="POST" action="{{ route('admin.users.store') }}" class="admin-form">
                    @csrf
                    <label for="new-name">Name</label>
                    <input id="new-name" name="name" value="{{ old('name') }}" autocomplete="name" required>

                    <label for="new-email">Email address</label>
                    <input id="new-email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required>

                    <label for="new-password">Password</label>
                    <input id="new-password" name="password" type="password" minlength="6" autocomplete="new-password" required>

                    <label for="new-password-confirmation">Confirm password</label>
                    <input id="new-password-confirmation" name="password_confirmation" type="password" minlength="6" autocomplete="new-password" required>

                    <div class="account-limit-fields">
                        <div>
                            <label for="new-device-limit">Allowed devices</label>
                            <input id="new-device-limit" name="device_limit" type="number" min="1" max="100" value="{{ old('device_limit', 1) }}" required>
                        </div>
                        <div>
                            <label for="new-child-limit">Accounts they can create</label>
                            <input id="new-child-limit" name="child_account_limit" type="number" min="0" max="100" value="{{ old('child_account_limit', 0) }}" required>
                        </div>
                    </div>

                    <label class="admin-checkbox">
                        <input type="checkbox" name="is_admin" value="1" @checked(old('is_admin'))>
                        <span>Allow this person to manage accounts</span>
                    </label>

                    <label class="admin-checkbox">
                        <input type="checkbox" name="can_add_movies" value="1" @checked(old('can_add_movies'))>
                        <span>Allow this person to add movies from search</span>
                    </label>

                    <button class="button button-primary button-wide" type="submit">Create account <span aria-hidden="true">→</span></button>
                </form>
            </section>

            <section class="admin-panel account-list-panel">
                <div class="account-list-heading">
                    <div>
                        <div class="eyebrow">YOUR PRIVATE CIRCLE</div>
                        <h2>Accounts</h2>
                    </div>
                    <form class="search-form account-search-form" method="GET" action="{{ route('admin.users.index') }}"
                          role="search" data-user-live-search data-current-query="{{ $search }}">
                        <label class="sr-only" for="user-search">Search accounts</label>
                        <span aria-hidden="true">⌕</span>
                        <input id="user-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Search name or email..." autocomplete="off">
                        @if ($search !== '')
                            <a class="clear-search" href="{{ route('admin.users.index') }}" aria-label="Clear search">×</a>
                        @endif
                    </form>
                </div>
                <p class="library-search-feedback sr-only" data-user-search-feedback role="status" aria-live="polite"></p>

                <div data-user-results>
                    <div class="account-list">
                        @forelse ($users as $user)
                            <article class="account-row">
                                <div class="account-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</div>
                                <div class="account-overview">
                                    <div class="account-identity">
                                        <strong>{{ $user->name }}</strong>
                                        @if ($user->is_admin)
                                            <span class="account-role-badge">Administrator</span>
                                        @endif
                                        @if ($user->is(auth()->user()))
                                            <span class="you-label">YOU</span>
                                        @endif
                                    </div>
                                    <span class="account-email">{{ $user->email }}</span>
                                    <span class="account-access-summary">
                                        {{ $user->active_devices_count }} / {{ $user->device_limit }} devices
                                        <span aria-hidden="true">·</span>
                                        {{ $user->children_count }} / {{ $user->child_account_limit }} created accounts
                                        <span aria-hidden="true">·</span>
                                        {{ $user->can_add_movies ? 'Can add movies' : 'Movie search disabled' }}
                                    </span>
                                    @if ($user->parent)
                                        <span class="account-parent-note">Created by {{ $user->parent->name }}</span>
                                    @endif
                                </div>
                                <div class="account-row-controls">
                                    <details class="account-editor">
                                        <summary class="text-button account-edit-trigger">Edit access</summary>
                                        <form method="POST" action="{{ route('admin.users.update', $user) }}" class="account-edit-form">
                                            @csrf
                                            @method('PATCH')
                                            <div class="account-edit-fields">
                                                <div>
                                                    <label for="name-{{ $user->id }}">Name</label>
                                                    <input id="name-{{ $user->id }}" name="name" value="{{ $user->name }}" required>
                                                </div>
                                                <div>
                                                    <label for="email-{{ $user->id }}">Email address</label>
                                                    <input id="email-{{ $user->id }}" name="email" type="email" value="{{ $user->email }}" required>
                                                </div>
                                            </div>
                                            <div class="account-edit-fields account-limit-fields">
                                                <div>
                                                    <label for="device-limit-{{ $user->id }}">Allowed devices</label>
                                                    <input id="device-limit-{{ $user->id }}" name="device_limit" type="number" min="1" max="100" value="{{ $user->device_limit }}" required>
                                                </div>
                                                <div>
                                                    <label for="child-limit-{{ $user->id }}">Accounts they can create</label>
                                                    <input id="child-limit-{{ $user->id }}" name="child_account_limit" type="number" min="0" max="100" value="{{ $user->child_account_limit }}" required>
                                                </div>
                                            </div>
                                            <div class="account-edit-fields">
                                                <div>
                                                    <label for="password-{{ $user->id }}">Assign a new password <span>(optional)</span></label>
                                                    <input id="password-{{ $user->id }}" name="password" type="password" minlength="6" autocomplete="new-password">
                                                </div>
                                                <div>
                                                    <label for="password-confirmation-{{ $user->id }}">Confirm new password</label>
                                                    <input id="password-confirmation-{{ $user->id }}" name="password_confirmation" type="password" minlength="6" autocomplete="new-password">
                                                </div>
                                            </div>
                                            <div class="account-row-actions">
                                                <input type="hidden" name="is_admin" value="{{ $user->is_admin ? '1' : '0' }}">
                                                <label class="admin-checkbox account-role">
                                                    <input type="checkbox" name="is_admin" value="1" @checked($user->is_admin) @disabled($user->is(auth()->user()))>
                                                    <span>{{ $user->is_admin ? 'Administrator' : 'Member' }}</span>
                                                </label>
                                                <input type="hidden" name="can_add_movies" value="0">
                                                <label class="admin-checkbox account-role">
                                                    <input type="checkbox" name="can_add_movies" value="1" @checked($user->can_add_movies)>
                                                    <span>Can add movies</span>
                                                </label>
                                                <button class="text-button account-save" type="submit">Save changes</button>
                                            </div>
                                        </form>
                                    </details>
                                    @if (! $user->is(auth()->user()))
                                        <form method="POST" action="{{ route('admin.users.destroy', $user) }}" onsubmit="return confirm('Remove this account? Its viewing history will also be deleted.')">
                                            @csrf
                                            @method('DELETE')
                                            <button class="text-button account-delete" type="submit">Remove</button>
                                        </form>
                                    @endif
                                </div>
                            </article>
                        @empty
                            <div class="empty-state account-empty-state">
                                <div class="eyebrow">{{ $search !== '' ? 'NO MATCHES THIS TIME' : 'YOUR PRIVATE CIRCLE' }}</div>
                                <h3>{{ $search !== '' ? 'No accounts match your search.' : 'No accounts have been added yet.' }}</h3>
                                <p>{{ $search !== '' ? 'Try another name or email address.' : 'Create an account to invite someone into your library.' }}</p>
                            </div>
                        @endforelse
                    </div>

                    @if ($users->hasPages())
                        <nav class="library-pagination" aria-label="Account pagination">
                            <span class="library-pagination-summary">
                                Showing {{ $users->firstItem() }}&ndash;{{ $users->lastItem() }} accounts
                            </span>
                            <div class="library-pagination-controls">
                                @if ($users->previousPageUrl())
                                    <a href="{{ $users->previousPageUrl() }}" rel="prev">Previous</a>
                                @else
                                    <span aria-disabled="true">Previous</span>
                                @endif
                                <span class="library-pagination-current" aria-current="page">Page {{ $users->currentPage() }}</span>
                                @if ($users->nextPageUrl())
                                    <a href="{{ $users->nextPageUrl() }}" rel="next">Next</a>
                                @else
                                    <span aria-disabled="true">Next</span>
                                @endif
                            </div>
                        </nav>
                    @endif
                </div>
            </section>
        </div>
    </div>
@endsection
