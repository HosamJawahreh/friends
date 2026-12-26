<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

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

        $defaultMailer = (string) config('mail.default');
        $defaultTransport = (string) config("mail.mailers.{$defaultMailer}.transport", $defaultMailer);
        $smtpUrl = (string) config('mail.mailers.smtp.url');
        $smtpUrlParts = $smtpUrl === '' ? [] : parse_url($smtpUrl);
        $smtpUrlParts = is_array($smtpUrlParts) ? $smtpUrlParts : [];
        $fromAddress = (string) config('mail.from.address');
        $fromDomain = substr(strrchr($fromAddress, '@') ?: '', 1);
        $host = (string) ($smtpUrlParts['host'] ?? config('mail.mailers.smtp.host'));
        $port = (string) ($smtpUrlParts['port'] ?? config('mail.mailers.smtp.port'));
        $scheme = (string) (($smtpUrlParts['scheme'] ?? null) ?: config('mail.mailers.smtp.scheme') ?: 'auto');

        $this->line('Configuration cache: '.(app()->configurationIsCached() ? 'enabled' : 'disabled'));
        $this->line('Application mailer: '.$defaultMailer.' ('.$defaultTransport.')');
        $this->line(sprintf(
            'SMTP target: %s:%s; encryption: %s; custom URL: %s',
            $host,
            $port,
            $scheme,
            $smtpUrl === '' ? 'no' : 'yes',
        ));
        $this->line(sprintf(
            'SMTP credentials: username %s; password %s',
            filled(config('mail.mailers.smtp.username')) ? 'configured' : 'missing',
            filled(config('mail.mailers.smtp.password')) ? 'configured' : 'missing',
        ));
        $this->line('Sender domain: '.($fromDomain !== '' ? $fromDomain : 'not configured'));

        if ($defaultMailer !== 'smtp') {
            $this->components->warn(
                'Application notifications use the default mailer above, not the SMTP mailer directly.',
            );
        }

        $reference = (string) Str::uuid();
        try {
            $sentMessage = Mail::mailer('smtp')->raw(
                "This is a Friends TV SMTP delivery test.\nDiagnostic reference: {$reference}\n",
                function (Message $message) use ($email, $reference): void {
                    $message->to($email)->subject('Friends TV email test '.$reference);
                },
            );
        } catch (Throwable $exception) {
            $errorMessage = $exception->getMessage();
            $secrets = [
                (string) config('mail.mailers.smtp.username'),
                $password,
                $smtpUrl,
            ];
            foreach (['user', 'pass'] as $credential) {
                if (isset($smtpUrlParts[$credential])) {
                    $urlCredential = (string) $smtpUrlParts[$credential];
                    $secrets[] = $urlCredential;
                    $secrets[] = rawurlencode($urlCredential);
                    $secrets[] = rawurldecode($urlCredential);
                }
            }
            foreach ($secrets as $secret) {
                if ($secret !== '') {
                    $errorMessage = str_replace($secret, '[redacted]', $errorMessage);
                }
            }

            $this->components->error('SMTP test failed: '.$exception::class.': '.$errorMessage);

            return self::FAILURE;
        }

        if ($sentMessage === null) {
            $this->components->error('The message was cancelled before it reached the SMTP transport.');

            return self::FAILURE;
        }

        $this->components->info('The SMTP relay accepted the test message for '.$email.'. Inbox delivery is not confirmed.');
        $this->line('Diagnostic reference: '.$reference);
        $this->line('SMTP message ID: '.$sentMessage->getMessageId());

        return self::SUCCESS;
    }
}
