<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0b0b0b">
    <link rel="icon" type="image/svg+xml" href="{{ asset('images/branding/favicon.svg') }}?v=2">
    <title>@yield('title', 'Friends Library') · {{ config('app.name', 'Friends Library') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    @auth
        <header class="site-header">
            <a class="brand" href="{{ route('home') }}" aria-label="Friends Library home">
                <picture class="brand-picture">
                    <source media="(max-width: 700px)" srcset="{{ asset('images/branding/friends-tv-logo-compact.webp') }}" type="image/webp">
                    <img class="brand-logo" src="{{ asset('images/branding/friends-tv-logo.webp') }}" alt="Friends TV" width="1200" height="400">
                </picture>
            </a>
            <nav class="header-nav" aria-label="Main navigation">
                <a href="{{ route('home') }}" class="{{ request()->routeIs('home') ? 'is-active' : '' }}">Home</a>
                <a href="{{ route('home') }}#seasons" class="{{ request()->routeIs('seasons.*') ? 'is-active' : '' }}">Seasons</a>
                <a href="{{ route('movies.index') }}" class="{{ request()->routeIs('movies.*') ? 'is-active' : '' }}">Movies</a>
                <a href="{{ route('home') }}#continue"><span class="nav-full">Continue Watching</span><span class="nav-compact">Continue</span></a>
                @can('manage-users')
                    <a href="{{ route('admin.episodes.uploads.index') }}" class="{{ request()->routeIs('admin.episodes.uploads.*') ? 'is-active' : '' }}"><span class="nav-full">Friends Episodes</span><span class="nav-compact">Episodes</span></a>
                    <a href="{{ route('admin.movies.index') }}" class="{{ request()->routeIs('admin.movies.*') ? 'is-active' : '' }}"><span class="nav-full">Add Movies</span><span class="nav-compact">Add Movie</span></a>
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
        </header>
    @endauth

    <main>
        @yield('content')
    </main>
</body>
</html>
