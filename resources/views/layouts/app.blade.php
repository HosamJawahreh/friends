<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0b0b0b">
    <link rel="icon" type="image/png" href="{{ asset('images/branding/friends-library-favicon.png') }}?v=1">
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
                <a href="{{ route('friends-library.index') }}" class="{{ request()->routeIs('friends-library.*', 'movies.*', 'series.*') ? 'is-active' : '' }}">Friends Library</a>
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
        </header>
    @endauth

    <main>
        @yield('content')
    </main>
</body>
</html>
