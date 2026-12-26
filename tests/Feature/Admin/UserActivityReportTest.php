<?php

namespace Tests\Feature\Admin;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\MovieWatchProgress;
use App\Models\Series;
use App\Models\User;
use App\Models\WatchProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserActivityReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admins_cannot_view_or_export_user_activity_reports(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->get(route('admin.reports.activity.index'))
            ->assertRedirect(route('login'));

        $this->actingAs($user)
            ->get(route('admin.reports.activity.index'))
            ->assertForbidden();

        $this->get(route('admin.reports.activity.export'))
            ->assertForbidden();
    }

    public function test_admins_can_filter_user_history_and_view_distinct_viewer_reports(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $firstViewer = User::factory()->create([
            'name' => 'Activity Search User',
            'email' => 'activity-search@example.com',
        ]);
        $secondViewer = User::factory()->create([
            'name' => 'Another Viewer',
            'email' => 'another-viewer@example.com',
        ]);

        $movie = Movie::query()->create([
            'title' => 'Shared Feature',
            'filename' => 'shared-feature.mp4',
            'disk_path' => 'movies/shared-feature.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);
        $series = Series::factory()->create(['title' => 'Activity Series']);
        $episode = Episode::query()->create([
            'series_id' => $series->id,
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The First Episode',
            'filename' => 'activity-series-s01e01.mp4',
            'disk_path' => 'series/activity-series-s01e01.mp4',
            'is_available' => true,
        ]);
        $secondEpisode = Episode::query()->create([
            'series_id' => $series->id,
            'season_number' => 1,
            'episode_number' => 2,
            'title' => 'The Second Episode',
            'filename' => 'activity-series-s01e02.mp4',
            'disk_path' => 'series/activity-series-s01e02.mp4',
            'is_available' => true,
        ]);
        $oldMovie = Movie::query()->create([
            'title' => 'Old Feature',
            'filename' => 'old-feature.mp4',
            'disk_path' => 'movies/old-feature.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);

        $firstMovieProgress = MovieWatchProgress::query()->create([
            'user_id' => $firstViewer->id,
            'movie_id' => $movie->id,
            'position_seconds' => 30,
            'duration_seconds' => 120,
        ]);
        MovieWatchProgress::query()->create([
            'user_id' => $secondViewer->id,
            'movie_id' => $movie->id,
            'position_seconds' => 120,
            'duration_seconds' => 120,
            'completed_at' => now()->subDays(2),
        ]);
        WatchProgress::query()->create([
            'user_id' => $firstViewer->id,
            'episode_id' => $episode->id,
            'position_seconds' => 75,
            'duration_seconds' => 100,
        ]);
        WatchProgress::query()->create([
            'user_id' => $firstViewer->id,
            'episode_id' => $secondEpisode->id,
            'position_seconds' => 25,
            'duration_seconds' => 100,
        ]);
        MovieWatchProgress::query()->create([
            'user_id' => $secondViewer->id,
            'movie_id' => $oldMovie->id,
            'position_seconds' => 25,
            'duration_seconds' => 100,
        ]);

        MovieWatchProgress::query()
            ->whereKey($firstMovieProgress->id)
            ->update(['updated_at' => now()->subDay()]);
        WatchProgress::query()
            ->where('user_id', $firstViewer->id)
            ->where('episode_id', $episode->id)
            ->update(['updated_at' => now()->subDays(3)]);
        WatchProgress::query()
            ->where('user_id', $firstViewer->id)
            ->where('episode_id', $secondEpisode->id)
            ->update(['updated_at' => now()->subDays(4)]);
        MovieWatchProgress::query()
            ->where('user_id', $secondViewer->id)
            ->where('movie_id', $movie->id)
            ->update(['updated_at' => now()->subDays(2)]);
        MovieWatchProgress::query()
            ->where('user_id', $secondViewer->id)
            ->where('movie_id', $oldMovie->id)
            ->update(['updated_at' => now()->subDays(35)]);

        $this->actingAs($admin)
            ->get(route('admin.reports.activity.index', [
                'period' => '7',
                'q' => 'Activity Search',
                'user' => $firstViewer->id,
            ]))
            ->assertOk()
            ->assertSee('User activity')
            ->assertSee('Activity Search User')
            ->assertSee('The First Episode')
            ->assertSee('75%')
            ->assertDontSee('Another Viewer')
            ->assertDontSee('Old Feature')
            ->assertViewHas('summary', static fn (array $summary): bool => $summary['active_viewers'] === 2
                && $summary['progress_items'] === 4
                && $summary['completed_items'] === 1)
            ->assertViewHas('topTitles', static fn ($topTitles): bool => $topTitles->first()->title === 'Shared Feature'
                && $topTitles->first()->viewer_count === 2
                && $topTitles->contains(fn ($title): bool => $title->content_type === 'Series'
                    && $title->title === 'Activity Series'
                    && $title->viewer_count === 1));
    }

    public static function reportPeriods(): array
    {
        return [
            'last 7 days' => ['7', 0],
            'last 30 days' => ['30', 1],
            'last 90 days' => ['90', 2],
            'all time' => ['all', 3],
        ];
    }

    #[DataProvider('reportPeriods')]
    public function test_period_filters_show_only_matching_saved_progress(string $period, int $expectedItems): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $viewer = User::factory()->create();

        foreach ([10, 60, 100] as $index => $daysAgo) {
            $movie = Movie::query()->create([
                'title' => "Period Feature {$index}",
                'filename' => "period-feature-{$index}.mp4",
                'disk_path' => "movies/period-feature-{$index}.mp4",
                'file_size_bytes' => 100,
                'is_available' => true,
            ]);
            $progress = MovieWatchProgress::query()->create([
                'user_id' => $viewer->id,
                'movie_id' => $movie->id,
                'position_seconds' => 25,
                'duration_seconds' => 100,
            ]);
            MovieWatchProgress::query()
                ->whereKey($progress->id)
                ->update(['updated_at' => now()->subDays($daysAgo)]);
        }
        $unstartedMovie = Movie::query()->create([
            'title' => 'Unstarted Feature',
            'filename' => 'unstarted-feature.mp4',
            'disk_path' => 'movies/unstarted-feature.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);
        MovieWatchProgress::query()->create([
            'user_id' => $viewer->id,
            'movie_id' => $unstartedMovie->id,
            'position_seconds' => 0,
            'duration_seconds' => 100,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.reports.activity.index', ['period' => $period]))
            ->assertOk()
            ->assertViewHas('summary', static fn (array $summary): bool => $summary['progress_items'] === $expectedItems
                && $summary['active_viewers'] === ($expectedItems === 0 ? 0 : 1));
    }

    public function test_csv_export_applies_filters_and_neutralizes_formula_cells(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $viewer = User::factory()->create([
            'name' => '=2+2 User',
            'email' => 'formula@example.com',
        ]);
        $recentMovie = Movie::query()->create([
            'title' => '=SUM(1,1) Feature',
            'filename' => 'formula-feature.mp4',
            'disk_path' => 'movies/formula-feature.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);
        $oldMovie = Movie::query()->create([
            'title' => 'Outside selected period',
            'filename' => 'old-report-feature.mp4',
            'disk_path' => 'movies/old-report-feature.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);

        $recentProgress = MovieWatchProgress::query()->create([
            'user_id' => $viewer->id,
            'movie_id' => $recentMovie->id,
            'position_seconds' => 50,
            'duration_seconds' => 100,
        ]);
        MovieWatchProgress::query()->create([
            'user_id' => $viewer->id,
            'movie_id' => $oldMovie->id,
            'position_seconds' => 10,
            'duration_seconds' => 100,
        ]);
        MovieWatchProgress::query()
            ->whereKey($recentProgress->id)
            ->update(['updated_at' => now()->subDay()]);
        MovieWatchProgress::query()
            ->where('user_id', $viewer->id)
            ->where('movie_id', $oldMovie->id)
            ->update(['updated_at' => now()->subDays(35)]);

        $response = $this->actingAs($admin)
            ->get(route('admin.reports.activity.export', [
                'period' => '7',
                'user' => $viewer->id,
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();

        $this->assertStringContainsString("'=2+2 User", $csv);
        $this->assertStringContainsString("'=SUM(1,1) Feature", $csv);
        $this->assertStringNotContainsString('Outside selected period', $csv);
    }
}
