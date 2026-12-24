@extends('layouts.app')

@section('title', 'Reset password')

@section('content')
    <div class="login-shell">
        <section class="login-card">
            <div class="login-kicker"><span></span> FRIENDS TV · ACCOUNT RECOVERY</div>
            <h1>Reset your <em>password.</em></h1>
            <p class="login-copy">Enter your email address and we will send a secure reset link.</p>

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

            <a class="auth-forgot-link" href="{{ route('login') }}">Back to sign in</a>
        </section>
    </div>
@endsection
