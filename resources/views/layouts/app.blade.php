<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0b0b0b">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/branding/friends-tv-favicon-32.png') }}?v=4">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('images/branding/friends-tv-favicon-192.png') }}?v=4">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/branding/apple-touch-icon.png') }}?v=4">
    <link rel="shortcut icon" href="{{ asset('favicon.ico') }}?v=4">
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
                    <source media="(max-width: 700px)" srcset="{{ asset('images/branding/friends-tv-logo-compact.webp') }}?v=3" type="image/webp">
                    <img class="brand-logo" src="{{ asset('images/branding/friends-tv-logo.webp') }}?v=3" alt="Friends TV" width="1200" height="400">
                </picture>
            </a>
            <nav class="header-nav" aria-label="Main navigation">
                <a href="{{ route('home') }}" class="{{ request()->routeIs('home', 'movies.*', 'series.*') ? 'is-active' : '' }}">{{ __('Home') }}</a>
                <a href="{{ route('friends-library.index') }}" class="{{ request()->routeIs('friends-library.*', 'seasons.*') ? 'is-active' : '' }}">{{ __('Friends Library') }}</a>
                <a href="{{ route('favorites.index') }}" class="{{ request()->routeIs('favorites.*') ? 'is-active' : '' }}">{{ __('Favorites') }}</a>
                <a href="{{ route('watch-history.index') }}" class="{{ request()->routeIs('watch-history.*') ? 'is-active' : '' }}">{{ __('Watch history') }}</a>
                <a href="{{ route('account.edit') }}" class="{{ request()->routeIs('account.*') ? 'is-active' : '' }}">{{ __('My Account') }}</a>
            </nav>
            <div class="account-menu">
                @can('manage-users')
                    <a class="admin-workspace-link" href="{{ route('admin.library.index') }}">{{ __('Admin') }}</a>
                @endcan
                <span class="account-greeting">{{ __('Hey') }}, {{ auth()->user()->name }}</span>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="text-button" type="submit">{{ __('Sign out') }}</button>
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
                    <a href="{{ route('home') }}" class="{{ request()->routeIs('home', 'movies.*', 'series.*') ? 'is-active' : '' }}">
                        <span>01</span><strong>{{ __('Home') }}</strong><i aria-hidden="true">→</i>
                    </a>
                    <a href="{{ route('friends-library.index') }}" class="{{ request()->routeIs('friends-library.*', 'seasons.*') ? 'is-active' : '' }}">
                        <span>02</span><strong>{{ __('Friends Library') }}</strong><i aria-hidden="true">→</i>
                    </a>
                    <a href="{{ route('favorites.index') }}" class="{{ request()->routeIs('favorites.*') ? 'is-active' : '' }}">
                        <span>03</span><strong>{{ __('Favorites') }}</strong><i aria-hidden="true">→</i>
                    </a>
                    <a href="{{ route('watch-history.index') }}" class="{{ request()->routeIs('watch-history.*') ? 'is-active' : '' }}">
                        <span>04</span><strong>{{ __('Watch history') }}</strong><i aria-hidden="true">→</i>
                    </a>
                    @can('manage-users')
                        <a href="{{ route('admin.library.index') }}" class="{{ request()->routeIs('admin.library.index', 'admin.library.movies.*') ? 'is-active' : '' }}">
                            <span>05</span><strong>Admin</strong><i aria-hidden="true">→</i>
                        </a>
                        <a href="{{ route('admin.users.index') }}" class="{{ request()->routeIs('admin.users.*') ? 'is-active' : '' }}">
                            <span>06</span><strong>Accounts</strong><i aria-hidden="true">→</i>
                        </a>
                        <a href="{{ route('admin.reports.activity.index') }}" class="{{ request()->routeIs('admin.reports.*') ? 'is-active' : '' }}">
                            <span>07</span><strong>Reports</strong><i aria-hidden="true">→</i>
                        </a>
                    @endcan
                    <a href="{{ route('admin.library.movies.create') }}" class="{{ request()->routeIs('admin.library.movies.*') ? 'is-active' : '' }}">
                        <span>{{ auth()->user()->can('manage-users') ? '08' : '05' }}</span><strong>Find movies</strong><i aria-hidden="true">→</i>
                    </a>
                    <a href="{{ route('admin.library.series.create') }}" class="{{ request()->routeIs('admin.library.series.*') ? 'is-active' : '' }}">
                        <span>{{ auth()->user()->can('manage-users') ? '09' : '06' }}</span><strong>Find series</strong><i aria-hidden="true">→</i>
                    </a>
                </nav>
                <form method="POST" action="{{ route('logout') }}" class="mobile-menu-signout">
                    @csrf
                    <button type="submit">{{ __('Sign out') }} <span aria-hidden="true">↗</span></button>
                </form>
            </div>
        </div>
        <nav class="mobile-app-nav {{ auth()->user()->can('add-movies') || auth()->user()->can('add-series') ? 'mobile-app-nav--with-add' : 'mobile-app-nav--standard' }}" aria-label="Primary mobile navigation">
            <a href="{{ route('home') }}" class="{{ request()->routeIs('home', 'movies.*', 'series.*') ? 'is-active' : '' }}" aria-label="{{ __('Home') }}">
                <svg viewBox="0 0 64 64" aria-hidden="true"><path d="M8.5 29.2 32 9l23.5 20.2v24.2a3.7 3.7 0 0 1-3.7 3.7H39.1V42.3a6.2 6.2 0 0 0-6.2-6.2h-1.8a6.2 6.2 0 0 0-6.2 6.2v14.8H12.2a3.7 3.7 0 0 1-3.7-3.7V29.2Z"/></svg>
                <small>{{ __('Home') }}</small>
            </a>
            <a href="{{ route('friends-library.index') }}" class="{{ request()->routeIs('friends-library.*', 'seasons.*') ? 'is-active' : '' }}" aria-label="{{ __('Friends') }}">
                <svg viewBox="0 0 64 64" aria-hidden="true"><g><rect x="10" y="29" width="44" height="28" rx="3.5"/><path d="M10.5 37.5h43M31.8 46.5v2.3" /><path d="m11 25 40.4-8.5a3.2 3.2 0 0 1 3.8 2.5l1.2 5.7L14 34.2 11 25Z"/><path d="m18.7 23.4 7 8.4m5-10.9 7 8.4m5-10.9 7 8.4"/></g></svg>
                <small>{{ __('Friends') }}</small>
            </a>
            <a href="{{ route('favorites.index') }}" class="mobile-app-add {{ request()->routeIs('favorites.*') ? 'is-active' : '' }}" aria-label="{{ __('Favorites') }}" title="{{ __('Favorites') }}">
                <svg viewBox="0 0 64 64" aria-hidden="true"><path d="M53.5 23.1c0 13.8-21.5 27.8-21.5 27.8S10.5 36.9 10.5 23.1a11.5 11.5 0 0 1 21.5-5.8 11.5 11.5 0 0 1 21.5 5.8Z"/></svg>
                <small>{{ __('Favorites') }}</small>
            </a>
            <a href="{{ route('watch-history.index') }}" class="{{ request()->routeIs('watch-history.*') ? 'is-active' : '' }}" aria-label="Watch history">
                <svg viewBox="0 0 64 64" aria-hidden="true"><g><path d="M12.6 23.5A23.2 23.2 0 1 1 11 38.8"/><path d="M12 10.5v14.8h14.8"/><path d="M33 19v14l9 5"/></g></svg>
                <small>{{ __('History') }}</small>
            </a>
            <a href="{{ route('account.edit') }}" class="{{ request()->routeIs('account.*') ? 'is-active' : '' }}" aria-label="Account">
                <svg viewBox="0 0 64 64" aria-hidden="true"><g><circle cx="32" cy="18.5" r="10.5"/><path d="M8.5 56c1.8-12.4 10.8-19.2 23.5-19.2S53.7 43.6 55.5 56"/></g></svg>
                <small>{{ __('Account') }}</small>
            </a>
        </nav>
    @endauth

    @if (session('locale_status'))
        <div class="locale-status" role="status">{{ session('locale_status') }}</div>
    @endif

    <main>
        @yield('content')
    </main>

    @auth
        <footer class="site-footer">
            <div class="site-footer-inner">
                <div class="site-footer-moments" aria-hidden="true">
                    @foreach ([
                        'thumbnails/city-night.webp',
                        'thumbnails/coffee.webp',
                        'thumbnails/duck.webp',
                        'thumbnails/foosball.webp',
                        'thumbnails/guitar.webp',
                        'thumbnails/pizza.webp',
                        'thumbnails/purple-frame.webp',
                        'hero/friends-central-perk-cover.jpeg',
                    ] as $moment)
                        <span class="site-footer-moment">
                            <img src="{{ asset('images/'.$moment) }}"
                                 alt=""
                                 width="360"
                                 height="200"
                                 loading="lazy"
                                 decoding="async">
                        </span>
                    @endforeach
                </div>
                <div class="site-footer-content">
                    <a class="site-footer-logo" href="{{ route('home') }}" aria-label="{{ __('Friends TV home') }}">
                        <img src="{{ asset('images/branding/friends-tv-logo-compact.webp') }}?v=3"
                             alt="Friends TV"
                             width="600"
                             height="200"
                             loading="lazy"
                             decoding="async">
                    </a>
                    <div class="site-footer-brand">
                        <span>{{ __('Made for the people who know every line.') }}</span>
                        <span>{{ __('FRIENDS TV · YOUR PRIVATE LIBRARY') }}</span>
                        <a class="site-footer-support-link" href="mailto:support@friendstv.online">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5.5h18v13H3z"/><path d="m3.5 6 8.5 7 8.5-7"/></svg>
                            <span>{{ __('Support') }}</span>
                            <strong>support@friendstv.online</strong>
                        </a>
                    </div>
                </div>
                <div class="footer-app-downloads" hidden>
                    <a class="android-app-download" href="{{ asset('downloads/friends-tv.apk') }}" download="friends-tv.apk">
                        <span class="android-app-download-mark">
                            <img src="{{ asset('images/branding/friends-tv-app-icon-512.png?v=4') }}" alt="" aria-hidden="true">
                        </span>
                        <span class="android-app-download-copy">
                            <small>PHONE &amp; TABLET</small>
                            <strong>Download Android App</strong>
                        </span>
                        <svg class="android-app-download-arrow" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <path d="M12 4v11m0 0 4-4m-4 4-4-4M5 18v2h14v-2" />
                        </svg>
                    </a>
                    <a class="android-app-download android-app-download--tv" href="{{ asset('downloads/friends-tv-smart-screen.apk') }}" download="friends-tv-smart-screen.apk">
                        <span class="android-app-download-mark">
                            <img src="{{ asset('images/branding/friends-tv-app-icon-512.png?v=4') }}" alt="" aria-hidden="true">
                        </span>
                        <span class="android-app-download-copy">
                            <small>ANDROID SMART SCREEN</small>
                            <strong>Download TV App</strong>
                        </span>
                        <svg class="android-app-download-arrow" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <path d="M12 4v11m0 0 4-4m-4 4-4-4M5 18v2h14v-2" />
                        </svg>
                    </a>
                </div>
            </div>
        </footer>
    @endauth
</body>
</html>
