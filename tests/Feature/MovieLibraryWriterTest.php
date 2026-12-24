<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\NewMovieAvailable;
use App\Support\MovieLibraryWriter;
use App\Support\PrivatePosterManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MovieLibraryWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_successfully_added_movie_notifies_all_users(): void
    {
        Notification::fake();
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

        Notification::assertSentTo($first, NewMovieAvailable::class);
        Notification::assertSentTo($second, NewMovieAvailable::class);
    }
}
