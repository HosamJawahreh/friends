@extends('layouts.app')

@section('title', 'Choose a new password')

@section('content')
    <div class="login-shell">
        <section class="login-card">
            <div class="login-kicker"><span></span> FRIENDS TV · SECURE ACCOUNT</div>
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
        </section>
    </div>
@endsection
