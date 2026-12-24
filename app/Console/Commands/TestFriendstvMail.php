<?php

namespace App\Console\Commands;

use App\Mail\PasswordResetLink;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class TestFriendstvMail extends Command
{
    protected $signature = 'friends:test-mail {email : Recipient email address}';

    protected $description = 'Send a Friends TV SMTP test email';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->components->error('Enter a valid recipient email address.');

            return self::FAILURE;
        }

        $password = (string) config('mail.mailers.smtp.password');
        if ($password === '') {
            $this->components->error('MAIL_PASSWORD is empty. Set the SMTP mailbox password before testing.');

            return self::FAILURE;
        }

        try {
            Mail::to($email)->send(new PasswordResetLink(
                'Friends TV',
                route('password.request'),
            ));
        } catch (\Throwable $exception) {
            $this->components->error('SMTP test failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Friends TV SMTP test email sent to '.$email.'.');

        return self::SUCCESS;
    }
}
