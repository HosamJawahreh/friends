<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserActivityReportController extends Controller
{
    private const PERIODS = [
        '7' => 'Last 7 days',
        '30' => 'Last 30 days',
        '90' => 'Last 90 days',
        'all' => 'All time',
    ];

    public function index(Request $request): View
    {
        $filters = $this->validatedFilters($request);
        $period = $filters['period'] ?? '30';
        $from = $this->periodStart($period);
        $search = trim($filters['q'] ?? '');

        $summary = $this->activityQuery($from)
            ->selectRaw('COUNT(DISTINCT user_id) as active_viewers')
            ->selectRaw('COUNT(*) as progress_items')
            ->first();
        $completedItemsQuery = $this->activityQuery(null)->whereNotNull('completed_at');

        if ($from !== null) {
            $completedItemsQuery->where('completed_at', '>=', $from);
        }

        $completedItems = $completedItemsQuery->count();

        $users = User::query()
            ->select(['id', 'name', 'email'])
            ->withCount([
                'movieWatchProgress as movie_progress_count' => function (EloquentBuilder $query) use ($from): void {
                    $query->where(function (EloquentBuilder $query): void {
                        $query->where('position_seconds', '>', 0)
                            ->orWhereNotNull('completed_at');
                    });

                    if ($from !== null) {
                        $query->where('updated_at', '>=', $from);
                    }
                },
                'watchProgress as episode_progress_count' => function (EloquentBuilder $query) use ($from): void {
                    $query->where(function (EloquentBuilder $query): void {
                        $query->where('position_seconds', '>', 0)
                            ->orWhereNotNull('completed_at');
                    });

                    if ($from !== null) {
                        $query->where('updated_at', '>=', $from);
                    }
                },
            ])
            ->when($search !== '', function (EloquentBuilder $query) use ($search): void {
                $query->where(function (EloquentBuilder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->simplePaginate(12)
            ->withQueryString();

        $selectedUser = isset($filters['user'])
            ? User::query()->findOrFail((int) $filters['user'])
            : null;

        $history = collect();

        if ($selectedUser !== null) {
            $history = $this->activityQuery($from)
                ->where('user_id', $selectedUser->id)
                ->orderByDesc('updated_at')
                ->orderBy('content_type')
                ->limit(20)
                ->get()
                ->map(function (object $item): object {
                    $duration = (float) ($item->duration_seconds ?? 0);
                    $item->progress_percent = $duration > 0
                        ? (int) min(100, round(((float) $item->position_seconds / $duration) * 100))
                        : null;
                    $item->updated_at = Carbon::parse($item->updated_at);
                    $item->completed_at = $item->completed_at === null
                        ? null
                        : Carbon::parse($item->completed_at);

                    return $item;
                });
        }

        return view('admin.reports.activity', [
            'period' => $period,
            'periodLabel' => self::PERIODS[$period],
            'periods' => self::PERIODS,
            'search' => $search,
            'exportUrl' => route('admin.reports.activity.export', array_filter([
                'period' => $period,
                'q' => $search,
                'user' => $selectedUser?->id,
            ], static fn ($value): bool => $value !== null && $value !== '')),
            'summary' => [
                'active_viewers' => (int) $summary->active_viewers,
                'progress_items' => (int) $summary->progress_items,
                'completed_items' => $completedItems,
            ],
            'topTitles' => $this->mostViewedTitles($from),
            'users' => $users,
            'selectedUser' => $selectedUser,
            'history' => $history,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->validatedFilters($request);
        $period = $filters['period'] ?? '30';
        $from = $this->periodStart($period);
        $search = trim($filters['q'] ?? '');

        $query = $this->activityQuery($from)
            ->when(isset($filters['user']), fn (QueryBuilder $query): QueryBuilder => $query->where('user_id', (int) $filters['user']))
            ->when($search !== '', function (QueryBuilder $query) use ($search): void {
                $query->where(function (QueryBuilder $query) use ($search): void {
                    $query->where('user_name', 'like', "%{$search}%")
                        ->orWhere('user_email', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('updated_at')
            ->orderBy('user_name')
            ->orderBy('content_type')
            ->orderBy('title');

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                throw new RuntimeException('Unable to open the user activity CSV output stream.');
            }

            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'User ID',
                'Name',
                'Email',
                'Content type',
                'Title',
                'Series',
                'Season',
                'Episode',
                'Position seconds',
                'Duration seconds',
                'Progress percent',
                'Completed',
                'Last progress update',
            ]);

            foreach ($query->cursor() as $item) {
                $duration = (float) ($item->duration_seconds ?? 0);
                $progressPercent = $duration > 0
                    ? (string) (int) min(100, round(((float) $item->position_seconds / $duration) * 100))
                    : '';

                fputcsv($output, [
                    $item->user_id,
                    $this->safeCsvCell($item->user_name),
                    $this->safeCsvCell($item->user_email),
                    $item->content_type,
                    $this->safeCsvCell($item->title),
                    $this->safeCsvCell($item->series_title),
                    $item->season_number,
                    $item->episode_number,
                    $item->position_seconds,
                    $item->duration_seconds,
                    $progressPercent,
                    $item->completed_at === null ? 'No' : 'Yes',
                    Carbon::parse($item->updated_at)->toIso8601String(),
                ]);
            }

            fclose($output);
        }, "friends-tv-user-activity-{$period}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array{period?: string, q?: string, user?: int|string}
     */
    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'period' => ['nullable', Rule::in(array_keys(self::PERIODS))],
            'q' => ['nullable', 'string', 'max:100'],
            'user' => ['nullable', 'integer', 'exists:users,id'],
        ]);
    }

    private function periodStart(string $period): ?Carbon
    {
        return $period === 'all' ? null : now()->subDays((int) $period);
    }

    private function activityQuery(?Carbon $from): QueryBuilder
    {
        $movieProgress = DB::table('movie_watch_progress as progress')
            ->join('users', 'users.id', '=', 'progress.user_id')
            ->join('movies', 'movies.id', '=', 'progress.movie_id')
            ->where(function (QueryBuilder $query): void {
                $query->where('progress.position_seconds', '>', 0)
                    ->orWhereNotNull('progress.completed_at');
            })
            ->select([
                'progress.user_id',
                'users.name as user_name',
                'users.email as user_email',
                DB::raw("'Movie' as content_type"),
                'movies.id as content_id',
                'movies.title as title',
                DB::raw('NULL as series_title'),
                DB::raw('NULL as season_number'),
                DB::raw('NULL as episode_number'),
                'progress.position_seconds',
                'progress.duration_seconds',
                'progress.completed_at',
                'progress.updated_at',
            ]);

        $episodeProgress = DB::table('watch_progress as progress')
            ->join('users', 'users.id', '=', 'progress.user_id')
            ->join('episodes', 'episodes.id', '=', 'progress.episode_id')
            ->join('series', 'series.id', '=', 'episodes.series_id')
            ->where(function (QueryBuilder $query): void {
                $query->where('progress.position_seconds', '>', 0)
                    ->orWhereNotNull('progress.completed_at');
            })
            ->select([
                'progress.user_id',
                'users.name as user_name',
                'users.email as user_email',
                DB::raw("'Episode' as content_type"),
                'episodes.id as content_id',
                'episodes.title as title',
                'series.title as series_title',
                'episodes.season_number',
                'episodes.episode_number',
                'progress.position_seconds',
                'progress.duration_seconds',
                'progress.completed_at',
                'progress.updated_at',
            ]);

        if ($from !== null) {
            $movieProgress->where('progress.updated_at', '>=', $from);
            $episodeProgress->where('progress.updated_at', '>=', $from);
        }

        return DB::query()->fromSub($movieProgress->unionAll($episodeProgress), 'activity');
    }

    /**
     * @return Collection<int, object>
     */
    private function mostViewedTitles(?Carbon $from): Collection
    {
        $movies = DB::table('movie_watch_progress as progress')
            ->join('movies', 'movies.id', '=', 'progress.movie_id')
            ->where(function (QueryBuilder $query): void {
                $query->where('progress.position_seconds', '>', 0)
                    ->orWhereNotNull('progress.completed_at');
            })
            ->selectRaw("'Movie' as content_type")
            ->addSelect('movies.id as content_id', 'movies.title')
            ->selectRaw('COUNT(DISTINCT progress.user_id) as viewer_count')
            ->when($from !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('progress.updated_at', '>=', $from))
            ->groupBy('movies.id', 'movies.title')
            ->get();

        $series = DB::table('watch_progress as progress')
            ->join('episodes', 'episodes.id', '=', 'progress.episode_id')
            ->join('series', 'series.id', '=', 'episodes.series_id')
            ->where(function (QueryBuilder $query): void {
                $query->where('progress.position_seconds', '>', 0)
                    ->orWhereNotNull('progress.completed_at');
            })
            ->selectRaw("'Series' as content_type")
            ->addSelect('series.id as content_id', 'series.title')
            ->selectRaw('COUNT(DISTINCT progress.user_id) as viewer_count')
            ->when($from !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('progress.updated_at', '>=', $from))
            ->groupBy('series.id', 'series.title')
            ->get();

        return $movies->concat($series)
            ->map(function (object $title): object {
                $title->viewer_count = (int) $title->viewer_count;

                return $title;
            })
            ->sort(function (object $left, object $right): int {
                $byViewerCount = $right->viewer_count <=> $left->viewer_count;

                return $byViewerCount !== 0
                    ? $byViewerCount
                    : strcasecmp($left->title, $right->title);
            })
            ->take(10)
            ->values();
    }

    private function safeCsvCell(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[\t\r\n ]*[=+\-@]/', $value) === 1
            ? "'".$value
            : $value;
    }
}
