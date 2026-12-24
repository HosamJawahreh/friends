@extends('layouts.app')

@section('title', 'Reset password')

@section('content')
    <div class="login-shell">
        <section class="login-card">
            <a class="brand login-brand" href="{{ route('login') }}" aria-label="Friends TV">
                <picture class="brand-picture">
                    <source media="(max-width: 700px)" srcset="{{ asset('images/branding/friends-tv-logo-compact.webp') }}?v=3" type="image/webp">
                    <img class="brand-logo" src="{{ asset('images/branding/friends-tv-logo.webp') }}?v=3" alt="Friends TV" width="1200" height="400">
                </picture>
            </a>
            <div class="login-kicker"><span></span> ACCOUNT RECOVERY · FRIENDS TV</div>
            <h1>Forgot your<br><em>password?</em></h1>
            <p class="login-copy">No worries. Enter your email and we will send a secure link to get you back to your library.</p>

            @if (session('status'))
                <div class="auth-status" role="status">{{ session('status') }}</div>
            @endif

            <form method="POST" action="{{ route('password.email') }}" class="login-form">
                @csrf
                <label for="reset-email">Email address</label>
                <input id="reset-email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required>
                @error('email')
                    <p class="field-error">{{ $message }}</p>
                @enderror
                <button class="button button-primary button-wide" type="submit">Send reset link <span aria-hidden="true">→</span></button>
            </form>

            <a class="auth-forgot-link" href="{{ route('login') }}"><span aria-hidden="true">←</span> Back to sign in</a>
            <p class="login-footnote">For your privacy, we will show the same response whether or not your email is registered.</p>
        </section>
        <aside class="login-art" aria-label="The Friends apartment and Central Perk">
            <img class="login-art-photo" src="{{ asset('images/backgrounds/apartment-couch.webp') }}" alt="">
            <div class="login-art-vignette"></div>
            <img class="login-art-perk" src="{{ asset('images/hero/central-perk-cafe.webp') }}" alt="Central Perk">
            <div class="art-caption"><span>NEW YORK CITY · EST. 1994</span><strong>Where every story<br>feels like coming home.</strong></div>
        </aside>
    </div>
@endsection
