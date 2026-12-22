<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureSingleMovieSearch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class EnsureSingleMovieSearchTest extends TestCase
{
    use RefreshDatabase;

    private const LOCK_KEY = 'movie-source:active-search';

    private const BUSY_MESSAGE = 'يوجد بحث آخر قيد التنفيذ حالياً. يرجى الانتظار حتى اكتماله.';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'movie_imports.providers' => [],
            'movie_imports.catalog_enabled' => false,
        ]);
    }

    public function test_first_search_acquires_the_global_lock_and_releases_it_after_success(): void
    {
        $request = Request::create('/manage/library/movies/source-search?title=Arrival');
        $wasLockedDuringRequest = false;

        $response = app(EnsureSingleMovieSearch::class)->handle($request, function () use (&$wasLockedDuringRequest) {
            $probe = Cache::lock(self::LOCK_KEY, 60);
            $wasLockedDuringRequest = ! $probe->get();

            return response('search completed');
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($wasLockedDuringRequest);
        $releasedLock = Cache::lock(self::LOCK_KEY, 60);
        $this->assertTrue($releasedLock->get());
        $releasedLock->release();
    }

    public function test_second_search_gets_immediate_conflict_without_changing_provider_status_cache(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $blockedProviderKey = 'movie-source-blocked:'.md5('FaselHD');
        Cache::put($blockedProviderKey, 'ACCESS_BLOCKED', now()->addMinutes(30));
        $activeSearch = Cache::lock(self::LOCK_KEY, 60);
        $this->assertTrue($activeSearch->get());

        try {
            $this->actingAs($admin)
                ->getJson(route('admin.library.movies.source-search', ['title' => 'Arrival']))
                ->assertConflict()
                ->assertExactJson(['message' => self::BUSY_MESSAGE]);
            $this->actingAs($admin)
                ->get(route('admin.library.movies.source-search', ['title' => 'Arrival']))
                ->assertConflict()
                ->assertSee(self::BUSY_MESSAGE);
        } finally {
            $activeSearch->release();
        }

        $this->assertSame('ACCESS_BLOCKED', Cache::get($blockedProviderKey));
        $this->assertFalse(Cache::has('movie-source-blocked:'.md5('Internet Archive')));
    }

    public function test_search_lock_is_released_when_the_search_throws_an_exception(): void
    {
        $this->assertLockReleasedAfterFailure(new RuntimeException('Search provider failed.'));
    }

    public function test_search_lock_is_released_when_the_search_times_out(): void
    {
        $this->assertLockReleasedAfterFailure(new RuntimeException('Movie search timed out.'));
    }

    public function test_a_new_search_succeeds_after_the_active_search_finishes(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $activeSearch = Cache::lock(self::LOCK_KEY, 60);
        $this->assertTrue($activeSearch->get());
        $activeSearch->release();

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Arrival']))
            ->assertOk();
    }

    public function test_search_lock_lease_exceeds_the_browser_and_archive_search_budgets(): void
    {
        $this->assertSame(1, config('movie_imports.browser_sessions.limit'));
        $this->assertSame(0, config('movie_imports.browser_sessions.queue_timeout_seconds'));
        $this->assertGreaterThanOrEqual(
            config('movie_imports.timeouts.overall_search_seconds')
                + config('movie_imports.archive.search_budget_seconds')
                + 60,
            config('movie_imports.search_lock_seconds'),
        );
    }

    private function assertLockReleasedAfterFailure(RuntimeException $failure): void
    {
        try {
            app(EnsureSingleMovieSearch::class)->handle(
                Request::create('/manage/library/movies/source-search?title=Arrival'),
                function () use ($failure): Response {
                    throw $failure;
                },
            );
            $this->fail('The downstream search failure should be rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $releasedLock = Cache::lock(self::LOCK_KEY, 60);
        $this->assertTrue($releasedLock->get());
        $releasedLock->release();
    }
}
