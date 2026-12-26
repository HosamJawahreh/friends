<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MovieLibraryWriter;
use App\Support\PrivatePosterManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

class MovieLibraryWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_successfully_added_movie_notifies_all_users(): void
    {
        config([
            'mail.default' => 'array',
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $first = User::factory()->create(['email' => 'first@example.com']);
        $second = User::factory()->create(['email' => 'second@example.com']);
        $posterManager = \Mockery::mock(PrivatePosterManager::class);
        $posterManager->shouldReceive('ensure')->once()->andReturn([
            'path' => null,
            'source' => null,
            'error' => null,
            'warning' => null,
        ]);
        $this->app->instance(PrivatePosterManager::class, $posterManager);

        app(MovieLibraryWriter::class)->store(
            'movies/new-movie.mp4',
            'new-movie.mp4',
            10,
            'New Movie',
            'A newly added movie.',
            '',
        );

        $recipients = Mail::mailer()->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $message): string => $message->getEnvelope()->getRecipients()[0]->getAddress())
            ->all();
        sort($recipients);
        $this->assertSame(['first@example.com', 'second@example.com'], $recipients);
        Queue::assertNothingPushed();
    }

    public function test_mail_failure_does_not_interrupt_movie_storage_or_other_recipients(): void
    {
        config([
            'mail.default' => 'array',
            'queue.default' => 'database',
        ]);
        Queue::fake();
        User::factory()->create(['email' => 'broken@example.com']);
        User::factory()->create(['email' => 'working@example.com']);
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            if ($event->message->getTo()[0]->getAddress() === 'broken@example.com') {
                throw new RuntimeException('Simulated SMTP failure.');
            }
        });
        $posterManager = \Mockery::mock(PrivatePosterManager::class);
        $posterManager->shouldReceive('ensure')->once()->andReturn([
            'path' => null,
            'source' => null,
            'error' => null,
            'warning' => null,
        ]);
        $this->app->instance(PrivatePosterManager::class, $posterManager);

        $result = app(MovieLibraryWriter::class)->store(
            'movies/new-movie.mp4',
            'new-movie.mp4',
            10,
            'New Movie',
            'A newly added movie.',
            '',
        );

        $this->assertModelExists($result['movie']);
        $recipients = Mail::mailer()->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $message): string => $message->getEnvelope()->getRecipients()[0]->getAddress())
            ->all();
        $this->assertSame(['working@example.com'], $recipients);
        Queue::assertNothingPushed();
    }
}
