<x-mail::message>
<div style="text-align:center;margin-bottom:24px;">
    <img src="{{ $message->embed(public_path('images/branding/friends-tv-email-logo.png')) }}" alt="Friends TV" width="280" style="display:block;max-width:280px;width:100%;height:auto;margin:0 auto;">
</div>

# Reset your Friends TV password

Hello {{ $name }},

Use the secure button below to choose a new password for your Friends TV account.

<x-mail::button :url="$resetUrl">
Reset my password
</x-mail::button>

This link expires for security. If you did not request a password reset, you can safely ignore this email.

Friends TV
</x-mail::message>
