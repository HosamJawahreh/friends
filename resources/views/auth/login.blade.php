@extends('layouts.app')

@section('title', 'Sign in')

@section('content')
    <div class="login-shell">
        <section class="login-card">
            <a class="brand login-brand" href="{{ route('login') }}" aria-label="Friends TV">
                <picture class="brand-picture">
                    <source media="(max-width: 700px)" srcset="{{ asset('images/branding/friends-tv-logo-compact.webp') }}?v=3" type="image/webp">
                    <img class="brand-logo" src="{{ asset('images/branding/friends-tv-logo.webp') }}?v=3" alt="Friends TV" width="1200" height="400">
                </picture>
            </a>
            <div class="login-kicker"><span></span> YOUR PRIVATE LITTLE CORNER</div>
            <h1>{{ __('Good to see') }}<br>{{ __('you') }} <em>{{ __('again.') }}</em></h1>
            <p class="login-copy">{{ __('Sign in to pick up right where your last episode left off.') }}</p>

            @if (session('status'))
                <div class="auth-status" role="status">{{ session('status') }}</div>
            @endif

            <form method="POST" action="{{ route('login.store') }}" class="login-form">
                @csrf
                <label for="email">{{ __('Email address') }}</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
                @error('email')
                    <p class="field-error">{{ $message }}</p>
                @enderror

                <label for="password">{{ __('Password') }}</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                @error('password')
                    <p class="field-error">{{ $message }}</p>
                @enderror

                <label class="remember-option">
                    <input type="checkbox" name="remember" value="1">
                    <span>{{ __('Keep me signed in') }}</span>
                </label>

                <button class="button button-primary button-wide" type="submit">{{ __('Come on in') }} <span aria-hidden="true">→</span></button>
                <a class="auth-forgot-link" href="{{ route('password.request') }}">{{ __('Forgot your password?') }}</a>
            </form>
            <p class="login-footnote">A private library for your people. No public sign-ups.</p>
        </section>
        <aside class="login-art" aria-label="The Friends apartment and Central Perk">
            <img class="login-art-photo" src="{{ asset('images/backgrounds/apartment-couch.webp') }}" alt="">
            <div class="login-art-vignette"></div>
            <img class="login-art-perk" src="{{ asset('images/hero/central-perk-cafe.webp') }}" alt="Central Perk">
            <div class="art-caption"><span>NEW YORK CITY · EST. 1994</span><strong>Where every story<br>feels like coming home.</strong></div>
        </aside>
    </div>
@endsection
