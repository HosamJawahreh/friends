@extends('layouts.app')

@section('title', 'User activity reports')

@section('content')
    <div class="page-shell admin-page admin-dashboard-shell">
        @include('admin.partials.sidebar')
        <main class="admin-dashboard-content">
            <header class="admin-heading user-report-heading">
                <div>
                    <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE HOUSEHOLD · ADMIN REPORTS</div>
                    <h1>User <em>activity.</em></h1>
                    <p>Understand what your household is watching using the latest saved movie and episode progress.</p>
                </div>
                <a class="button button-secondary" href="{{ $exportUrl }}">
                    Download CSV <span aria-hidden="true">↓</span>
                </a>
            </header>

            @if ($errors->any())
                <div class="admin-errors" role="alert">
                    @foreach ($errors->all() as $error)
                        <p>{{ $error }}</p>
                    @endforeach
                </div>
            @endif

            <form class="user-report-filters" method="GET" action="{{ route('admin.reports.activity.index') }}">
                <div class="user-report-search">
                    <label for="activity-search">Find an account</label>
                    <input id="activity-search" type="search" name="q" value="{{ $search }}" maxlength="100"
                           placeholder="Search by name or email" autocomplete="off">
                </div>
                <div class="user-report-period">
                    <label for="activity-period">Report period</label>
                    <select id="activity-period" name="period">
                        @foreach ($periods as $value => $label)
                            <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="button button-primary" type="submit">Apply filters <span aria-hidden="true">→</span></button>
            </form>

            <section class="admin-stat-grid admin-overview-stat-grid user-report-stat-grid" aria-label="Viewing activity summary">
                <article class="admin-stat-card">
                    <span>Active viewers</span>
                    <strong>{{ number_format($summary['active_viewers']) }}</strong>
                    <small>Accounts with saved progress in {{ strtolower($periodLabel) }}</small>
                </article>
                <article class="admin-stat-card">
                    <span>Items with recent progress</span>
                    <strong>{{ number_format($summary['progress_items']) }}</strong>
                    <small>Latest movie or episode progress updates</small>
                </article>
                <article class="admin-stat-card">
                    <span>Completed items</span>
                    <strong>{{ number_format($summary['completed_items']) }}</strong>
                    <small>Items completed in {{ strtolower($periodLabel) }}</small>
                </article>
            </section>

            <div class="user-report-insights">
                <section class="admin-panel" aria-labelledby="popular-titles-heading">
                    <div class="user-report-panel-heading">
                        <div>
                            <div class="eyebrow">HOUSEHOLD FAVORITES</div>
                            <h2 id="popular-titles-heading">Most-watched titles</h2>
                        </div>
                        <span class="user-report-period-note">{{ $periodLabel }}</span>
                    </div>
                    <p class="user-report-panel-copy">Ranked by distinct accounts with saved progress, not play counts.</p>

                    @if ($topTitles->isNotEmpty())
                        <ol class="user-report-title-list">
                            @foreach ($topTitles as $index => $title)
                                <li>
                                    <span class="user-report-rank">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</span>
                                    <span class="user-report-title-copy">
                                        <span class="user-report-kind">{{ $title->content_type }}</span>
                                        <strong>{{ $title->title }}</strong>
                                    </span>
                                    <span class="user-report-viewers">
                                        {{ number_format($title->viewer_count) }}
                                        <small>{{ $title->viewer_count === 1 ? 'viewer' : 'viewers' }}</small>
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <div class="user-report-empty">
                            <strong>No viewing progress yet</strong>
                            <p>Saved movie or episode progress will appear here.</p>
                        </div>
                    @endif
                </section>

                <aside class="admin-panel user-report-data-note" aria-labelledby="report-data-note-heading">
                    <div class="eyebrow">HOW TO READ THIS</div>
                    <h2 id="report-data-note-heading">Saved progress, not sessions</h2>
                    <p>Friends TV stores each account’s latest progress for a movie or episode. These reports cannot show exact total watch time, play counts, or a complete playback timeline.</p>
                    <p>Use the date filter to see items whose latest progress was updated during that period.</p>
                </aside>
            </div>

            <section class="admin-panel user-report-accounts" aria-labelledby="report-accounts-heading">
                <div class="user-report-panel-heading">
                    <div>
                        <div class="eyebrow">ACCOUNT INSIGHTS</div>
                        <h2 id="report-accounts-heading">People in your library</h2>
                    </div>
                    <span class="user-report-period-note">{{ $periodLabel }}</span>
                </div>

                @if ($users->isNotEmpty())
                    <ul class="user-report-account-list">
                        @foreach ($users as $user)
                            @php
                                $progressItemCount = $user->movie_progress_count + $user->episode_progress_count;
                                $userReportUrl = route('admin.reports.activity.index', array_filter([
                                    'period' => $period,
                                    'q' => $search,
                                    'user' => $user->id,
                                ], static fn ($value): bool => $value !== null && $value !== ''));
                            @endphp
                            <li>
                                <a class="user-report-account-row {{ $selectedUser?->is($user) ? 'is-selected' : '' }}"
                                   href="{{ $userReportUrl }}"
                                   @if ($selectedUser?->is($user)) aria-current="true" @endif>
                                    <span class="user-report-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                                    <span class="user-report-account-copy">
                                        <strong>{{ $user->name }}</strong>
                                        <small>{{ $user->email }}</small>
                                    </span>
                                    <span class="user-report-account-count">
                                        {{ number_format($progressItemCount) }}
                                        <small>{{ $progressItemCount === 1 ? 'item' : 'items' }}</small>
                                    </span>
                                    <span class="user-report-account-action">View history <span aria-hidden="true">→</span></span>
                                </a>
                            </li>
                        @endforeach
                    </ul>

                    @if ($users->hasPages())
                        <nav class="user-report-pagination" aria-label="User report pagination">
                            <span>Page {{ $users->currentPage() }}</span>
                            <div>
                                @if ($users->previousPageUrl())
                                    <a href="{{ $users->previousPageUrl() }}" rel="prev">Previous</a>
                                @else
                                    <span aria-disabled="true">Previous</span>
                                @endif
                                @if ($users->nextPageUrl())
                                    <a href="{{ $users->nextPageUrl() }}" rel="next">Next</a>
                                @else
                                    <span aria-disabled="true">Next</span>
                                @endif
                            </div>
                        </nav>
                    @endif
                @else
                    <div class="user-report-empty">
                        <strong>No accounts match this search</strong>
                        <p>Try a different name or email address.</p>
                    </div>
                @endif
            </section>

            @if ($selectedUser !== null)
                <section class="admin-panel user-report-history" aria-labelledby="selected-user-history-heading">
                    <div class="user-report-panel-heading">
                        <div>
                            <div class="eyebrow">LATEST SAVED WATCH HISTORY</div>
                            <h2 id="selected-user-history-heading">{{ $selectedUser->name }}</h2>
                            <p class="user-report-panel-copy">{{ $selectedUser->email }} <span aria-hidden="true">·</span> Latest 20 items in {{ strtolower($periodLabel) }}</p>
                        </div>
                        <a class="user-report-clear-selection" href="{{ route('admin.reports.activity.index', array_filter(['period' => $period, 'q' => $search], static fn ($value): bool => $value !== '')) }}">
                            Close history <span aria-hidden="true">×</span>
                        </a>
                    </div>

                    @if ($history->isNotEmpty())
                        <ol class="user-report-history-list">
                            @foreach ($history as $item)
                                <li class="user-report-history-row">
                                    <div class="user-report-history-main">
                                        <div class="user-report-history-meta">
                                            <span class="user-report-kind">{{ $item->content_type }}</span>
                                            <time datetime="{{ $item->updated_at->toIso8601String() }}">Updated {{ $item->updated_at->format('M j, Y · g:i A') }}</time>
                                        </div>
                                        <h3>{{ $item->title }}</h3>
                                        @if ($item->content_type === 'Episode')
                                            <p>{{ $item->series_title }} <span aria-hidden="true">·</span> S{{ str_pad((string) $item->season_number, 2, '0', STR_PAD_LEFT) }}E{{ str_pad((string) $item->episode_number, 2, '0', STR_PAD_LEFT) }}</p>
                                        @endif
                                        @if ($item->progress_percent !== null)
                                            <div class="user-report-progress" role="progressbar"
                                                 aria-label="Saved progress for {{ $item->title }}"
                                                 aria-valuemin="0" aria-valuemax="100"
                                                 aria-valuenow="{{ $item->progress_percent }}">
                                                <span style="width: {{ $item->progress_percent }}%"></span>
                                            </div>
                                        @endif
                                        <span class="user-report-progress-copy">
                                            @if ($item->completed_at !== null)
                                                Completed {{ $item->completed_at->format('M j, Y') }}
                                            @elseif ($item->progress_percent !== null)
                                                {{ $item->progress_percent }}% saved
                                            @else
                                                {{ number_format((float) $item->position_seconds, 0) }} seconds saved
                                            @endif
                                            @if ($item->duration_seconds !== null)
                                                <span aria-hidden="true">·</span>
                                                {{ number_format((float) $item->position_seconds, 0) }} / {{ number_format((float) $item->duration_seconds, 0) }} seconds
                                            @endif
                                        </span>
                                    </div>
                                    @if ($item->completed_at !== null)
                                        <span class="user-report-completed-badge">Complete</span>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <div class="user-report-empty">
                            <strong>No saved progress for this period</strong>
                            <p>Choose a wider date range to see this account’s latest history.</p>
                        </div>
                    @endif
                </section>
            @endif
        </main>
    </div>
@endsection
