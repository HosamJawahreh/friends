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
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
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
        <nav class="mobile-app-nav {{ auth()->user()->can('add-movies') ? 'mobile-app-nav--with-add' : 'mobile-app-nav--standard' }}" aria-label="Primary mobile navigation">
            <a href="{{ route('home') }}" class="{{ request()->routeIs('home') ? 'is-active' : '' }}" aria-label="Home">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.8 12 3l9 7.8v9.2a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z"/></svg>
            </a>
            <a href="{{ route('friends-library.index') }}" class="{{ request()->routeIs('friends-library.*', 'movies.*', 'series.*') ? 'is-active' : '' }}" aria-label="Library">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18v15H3z"/><path d="M3 6l3-3h12l3 3M7 3l-2 3m6-3-2 3m6-3-2 3"/></svg>
            </a>
            @can('add-movies')
                <a href="{{ route('admin.library.movies.create') }}" class="mobile-app-add" aria-label="Import movie">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                </a>
                <a href="{{ route('watch-history.index') }}" class="{{ request()->routeIs('watch-history.*') ? 'is-active' : '' }}" aria-label="Watch history">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg>
                </a>
            @endcan
            @cannot('add-movies')
                <a href="{{ route('watch-history.index') }}" class="{{ request()->routeIs('watch-history.*') ? 'is-active' : '' }}" aria-label="Watch history">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg>
                </a>
            @endcannot
            <a href="{{ route('account.edit') }}" class="{{ request()->routeIs('account.*') ? 'is-active' : '' }}" aria-label="Account">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c.7-4 3.4-6 8-6s7.3 2 8 6"/></svg>
            </a>
        </nav>
    @endauth

    <main>
        @yield('content')
    </main>
</body>
</html>
