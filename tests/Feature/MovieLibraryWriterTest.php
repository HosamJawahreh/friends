<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MovieLibraryWriter;
use App\Support\PrivatePosterManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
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
        $brokenRecipient = User::factory()->create(['email' => 'broken@example.com']);
        $workingRecipient = User::factory()->create(['email' => 'working@example.com']);
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            static $failedOnce = false;
            if ($event->message->getTo()[0]->getAddress() !== 'broken@example.com' || $failedOnce) {
                return;
            }

            $failedOnce = true;
            throw new RuntimeException('Simulated SMTP failure.');
        });
        $posterManager = \Mockery::mock(PrivatePosterManager::class);
        $posterManager->shouldReceive('ensure')->once()->andReturn([
            'path' => null,
            'source' => null,
            'error' => null,
            'warning' => null,
        ]);
        $this->app->instance(PrivatePosterManager::class, $posterManager);

        $writer = app(MovieLibraryWriter::class);
        $firstResult = $writer->store(
            'movies/new-movie.mp4',
            'new-movie.mp4',
            10,
            'New Movie',
            'A newly added movie.',
            '',
            'reused-upload-id',
        );
        $this->assertSame(
            [$workingRecipient->id],
            $firstResult['movie']->source_metadata['new_movie_notifications_sent_to'],
        );
        $this->assertSame(0, Artisan::call('friends:retry-library-completion-emails'));
        $movie = $firstResult['movie']->fresh();

        $this->assertModelExists($movie);
        $recipients = Mail::mailer()->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $message): string => $message->getEnvelope()->getRecipients()[0]->getAddress())
            ->all();
        $this->assertSame(['working@example.com', 'broken@example.com'], $recipients);
        $this->assertSame(
            [$workingRecipient->id, $brokenRecipient->id],
            $movie->source_metadata['new_movie_notifications_sent_to'],
        );
        $this->assertArrayHasKey('new_movie_notification_sent_at', $movie->source_metadata);
        Queue::assertNothingPushed();
    }
}
