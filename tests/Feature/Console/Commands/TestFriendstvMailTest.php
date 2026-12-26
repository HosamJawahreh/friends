<?php

namespace Tests\Feature\Console\Commands;

use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TestFriendstvMailTest extends TestCase
{
    public function test_command_uses_smtp_even_when_another_mailer_is_the_default(): void
    {
        config([
            'mail.default' => 'log',
            'mail.mailers.smtp' => [
                'transport' => 'array',
                'password' => 'test-only-password',
            ],
        ]);

        $this->artisan('friends:test-mail', ['email' => 'test@example.com'])
            ->assertExitCode(0)
            ->expectsOutputToContain('Application mailer: log')
            ->expectsOutputToContain('SMTP target:')
            ->expectsOutputToContain('SMTP relay accepted')
            ->expectsOutputToContain('SMTP message ID:');

        $messages = Mail::mailer('smtp')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString(
            'Friends TV email test',
            $messages->first()->getOriginalMessage()->getSubject(),
        );
        $this->assertStringContainsString(
            'Diagnostic reference:',
            $messages->first()->getOriginalMessage()->getTextBody(),
        );
    }
}
