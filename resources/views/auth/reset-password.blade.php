@extends('layouts.app')

@section('title', 'Choose a new password')

@section('content')
    <div class="login-shell">
        <section class="login-card">
            <a class="brand login-brand" href="{{ route('login') }}" aria-label="Friends TV">
                <picture class="brand-picture">
                    <source media="(max-width: 700px)" srcset="{{ asset('images/branding/friends-tv-logo-compact.webp') }}?v=3" type="image/webp">
                    <img class="brand-logo" src="{{ asset('images/branding/friends-tv-logo.webp') }}?v=3" alt="Friends TV" width="1200" height="400">
                </picture>
            </a>
            <div class="login-kicker"><span></span> SECURE ACCOUNT · FRIENDS TV</div>
            <h1>Choose a new <em>password.</em></h1>

            <form method="POST" action="{{ route('password.update') }}" class="login-form">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <label for="reset-password-email">Email address</label>
                <input id="reset-password-email" name="email" type="email" value="{{ old('email', $email) }}" autocomplete="email" required>
                <label for="reset-password">New password</label>
                <input id="reset-password" name="password" type="password" minlength="6" autocomplete="new-password" required>
                <label for="reset-password-confirmation">Confirm new password</label>
                <input id="reset-password-confirmation" name="password_confirmation" type="password" minlength="6" autocomplete="new-password" required>
                @error('email')
                    <p class="field-error">{{ $message }}</p>
                @enderror
                @error('password')
                    <p class="field-error">{{ $message }}</p>
                @enderror
                <button class="button button-primary button-wide" type="submit">Reset password <span aria-hidden="true">→</span></button>
            </form>
            <a class="auth-forgot-link" href="{{ route('login') }}"><span aria-hidden="true">←</span> Back to sign in</a>
        </section>
        <aside class="login-art" aria-label="The Friends apartment and Central Perk">
            <img class="login-art-photo" src="{{ asset('images/backgrounds/apartment-couch.webp') }}" alt="">
            <div class="login-art-vignette"></div>
            <img class="login-art-perk" src="{{ asset('images/hero/central-perk-cafe.webp') }}" alt="Central Perk">
            <div class="art-caption"><span>NEW YORK CITY · EST. 1994</span><strong>Where every story<br>feels like coming home.</strong></div>
        </aside>
    </div>
@endsection
