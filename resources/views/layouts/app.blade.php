<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0b0b0b">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/branding/friends-tv-favicon-32.png') }}?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('images/branding/friends-tv-favicon-192.png') }}?v=2">
    <link rel="icon" type="image/svg+xml" href="{{ asset('images/branding/favicon.svg') }}?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/branding/apple-touch-icon.png') }}?v=2">
    <link rel="shortcut icon" href="{{ asset('favicon.ico') }}?v=2">
    <title>@yield('title', 'Friends TV') · {{ config('app.name', 'Friends TV') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    @auth
        <header class="site-header">
            <a class="brand" href="{{ route('home') }}" aria-label="Friends TV home">
                <picture class="brand-picture">
                    <source media="(max-width: 700px)" srcset="{{ asset('images/branding/friends-tv-logo-compact.webp') }}" type="image/webp">
                    <img class="brand-logo" src="{{ asset('images/branding/friends-tv-logo.webp') }}" alt="Friends TV" width="1200" height="400">
                </picture>
            </a>
            <nav class="header-nav" aria-label="Main navigation">
                <a href="{{ route('home') }}" class="{{ request()->routeIs('home') ? 'is-active' : '' }}">Home</a>
                <a href="{{ route('friends-library.index') }}" class="{{ request()->routeIs('friends-library.*', 'movies.*', 'series.*') ? 'is-active' : '' }}">Friends TV</a>
                <a href="{{ route('watch-history.index') }}" class="{{ request()->routeIs('watch-history.*') ? 'is-active' : '' }}">Watch history</a>
                <a href="{{ route('account.edit') }}" class="{{ request()->routeIs('account.*') ? 'is-active' : '' }}">My Account</a>
                @can('manage-users')
                    <a href="{{ route('admin.library.index') }}" class="{{ request()->routeIs('admin.library.*') ? 'is-active' : '' }}"><span class="nav-full">Library Studio</span><span class="nav-compact">Library</span></a>
                    <a href="{{ route('admin.users.index') }}" class="{{ request()->routeIs('admin.users.*') ? 'is-active' : '' }}"><span class="nav-full">Accounts</span><span class="nav-compact">Users</span></a>
                @endcan
            </nav>
            <div class="account-menu">
                <span class="account-greeting">Hey, {{ auth()->user()->name }}</span>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="text-button" type="submit">Sign out</button>
                </form>
            </div>
            <button class="mobile-menu-toggle" type="button" aria-label="Open navigation menu" aria-expanded="false"
                    aria-controls="mobile-navigation" data-mobile-menu-toggle>
                <span></span><span></span><span></span>
            </button>
        </header>
        <div class="mobile-menu" id="mobile-navigation" data-mobile-menu hidden>
            <button class="mobile-menu-backdrop" type="button" aria-label="Close navigation menu" data-mobile-menu-close></button>
            <div class="mobile-menu-panel" role="dialog" aria-modal="true" aria-label="Navigation menu">
                <div class="mobile-menu-heading">
                    <div>
                        <span class="mobile-menu-eyebrow">YOUR PRIVATE LIBRARY</span>
                        <strong>Hey, {{ auth()->user()->name }}</strong>
                    </div>
                    <button class="mobile-menu-close" type="button" aria-label="Close navigation menu" data-mobile-menu-close>
                        <span></span><span></span>
                    </button>
                </div>
                <nav class="mobile-menu-nav" aria-label="Mobile navigation">
                    <a href="{{ route('home') }}" class="{{ request()->routeIs('home') ? 'is-active' : '' }}">
                        <span>01</span><strong>Home</strong><i aria-hidden="true">→</i>
                    </a>
                    <a href="{{ route('friends-library.index') }}" class="{{ request()->routeIs('friends-library.*', 'movies.*', 'series.*') ? 'is-active' : '' }}">
                        <span>02</span><strong>Friends TV</strong><i aria-hidden="true">→</i>
                    </a>
                    <a href="{{ route('watch-history.index') }}" class="{{ request()->routeIs('watch-history.*') ? 'is-active' : '' }}">
                        <span>03</span><strong>Watch history</strong><i aria-hidden="true">→</i>
                    </a>
                    <a href="{{ route('account.edit') }}" class="{{ request()->routeIs('account.*') ? 'is-active' : '' }}">
                        <span>04</span><strong>My Account</strong><i aria-hidden="true">→</i>
                    </a>
                    @can('add-movies')
                        <a href="{{ route('admin.library.movies.create') }}" class="{{ request()->routeIs('admin.library.movies.create', 'admin.library.movies.source-search') ? 'is-active' : '' }}">
                            <span>05</span><strong>Add new Movie</strong><i aria-hidden="true">→</i>
                        </a>
                    @endcan
                    @can('manage-users')
                        <a href="{{ route('admin.library.index') }}" class="{{ request()->routeIs('admin.library.*') ? 'is-active' : '' }}">
                            <span>06</span><strong>Library Studio</strong><i aria-hidden="true">→</i>
                        </a>
                        <a href="{{ route('admin.users.index') }}" class="{{ request()->routeIs('admin.users.*') ? 'is-active' : '' }}">
                            <span>07</span><strong>Accounts</strong><i aria-hidden="true">→</i>
                        </a>
                    @endcan
                </nav>
                <form method="POST" action="{{ route('logout') }}" class="mobile-menu-signout">
                    @csrf
                    <button type="submit">Sign out <span aria-hidden="true">↗</span></button>
                </form>
            </div>
        </div>
        <nav class="mobile-app-nav" aria-label="Primary mobile navigation">
            <a href="{{ route('home') }}" class="{{ request()->routeIs('home') ? 'is-active' : '' }}"><span aria-hidden="true">⌂</span><small>Home</small></a>
            <a href="{{ route('friends-library.index') }}" class="{{ request()->routeIs('friends-library.*', 'movies.*', 'series.*') ? 'is-active' : '' }}"><span aria-hidden="true">▦</span><small>Library</small></a>
            <a href="{{ route('watch-history.index') }}" class="{{ request()->routeIs('watch-history.*') ? 'is-active' : '' }}"><span aria-hidden="true">◷</span><small>History</small></a>
            <a href="{{ route('account.edit') }}" class="{{ request()->routeIs('account.*') ? 'is-active' : '' }}"><span aria-hidden="true">●</span><small>Account</small></a>
        </nav>
    @endauth

    <main>
        @yield('content')
    </main>
</body>
</html>
