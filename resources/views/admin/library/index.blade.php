@extends('layouts.app')

@section('title', 'Library Studio')

@section('content')
    <div class="page-shell admin-page admin-dashboard-shell">
        @include('admin.partials.sidebar')
        <div class="admin-dashboard-content">
            <section class="admin-heading admin-overview-heading">
                <div>
                    <div class="eyebrow"><span class="eyebrow-dot"></span> LIBRARY STUDIO · ADMIN OVERVIEW</div>
                    <h1>Your library, <em>at a glance.</em></h1>
                    <p>Track your collection, catch import issues, and get to the tools you use most.</p>
                </div>
                <a class="button button-secondary" href="{{ route('friends-library.index') }}">View Friends page <span aria-hidden="true">↗</span></a>
            </section>

            @if (session('status'))
                <div class="library-studio-status" role="status">{{ session('status') }}</div>
            @endif

            <section class="admin-stat-grid admin-overview-stat-grid" aria-label="Library summary">
                <a class="admin-stat-card" href="{{ route('admin.library.movies.create', ['tab' => 'collection']) }}">
                    <span>Movies</span>
                    <strong>{{ $movieCount }}</strong>
                    <small>Available to watch</small>
                </a>
                <a class="admin-stat-card" href="{{ route('admin.library.series.create', ['tab' => 'collection']) }}">
                    <span>Series</span>
                    <strong>{{ $seriesCount }}</strong>
                    <small>{{ $episodeCount }} episodes available</small>
                </a>
                <a class="admin-stat-card" href="{{ route('admin.library.series.create', ['tab' => 'find']) }}">
                    <span>Active imports</span>
                    <strong>{{ $activeImportCount }}</strong>
                    <small>{{ $failedImportCount }} failed import{{ $failedImportCount === 1 ? '' : 's' }}</small>
                </a>
                <a class="admin-stat-card" href="{{ route('admin.users.index') }}">
                    <span>Accounts</span>
                    <strong>{{ $userCount }}</strong>
                    <small>{{ $pendingSetupCount }} awaiting password setup</small>
                </a>
                <div class="admin-stat-card admin-stat-card--health">
                    <span>System</span>
                    <strong>{{ count($importReadiness['missing']) === 0 ? 'Ready' : 'Attention' }}</strong>
                    <small>{{ count($importReadiness['missing']) === 0 ? 'Import tools are available' : count($importReadiness['missing']).' setup issue'.(count($importReadiness['missing']) === 1 ? '' : 's') }}</small>
                </div>
            </section>

            <section class="admin-action-grid admin-overview-actions" aria-label="Admin shortcuts">
                <a class="admin-action-card" href="{{ route('admin.library.movies.create') }}">
                    <span class="eyebrow">MOVIES</span>
                    <strong>Add a movie</strong>
                    <span>Find a title to import or upload a video file.</span>
                    <span class="admin-action-link">Open Movie Studio <span aria-hidden="true">→</span></span>
                </a>
                <a class="admin-action-card" href="{{ route('admin.library.series.create') }}">
                    <span class="eyebrow">SERIES</span>
                    <strong>Add a series</strong>
                    <span>Import a full series or manage its episodes.</span>
                    <span class="admin-action-link">Open Series Studio <span aria-hidden="true">→</span></span>
                </a>
                <a class="admin-action-card" href="{{ route('admin.users.index') }}">
                    <span class="eyebrow">ACCOUNTS</span>
                    <strong>Manage people</strong>
                    <span>Invite members and manage devices and access.</span>
                    <span class="admin-action-link">Open Accounts <span aria-hidden="true">→</span></span>
                </a>
            </section>

            <div class="admin-overview-detail-grid">
                <section class="admin-panel admin-activity-panel" aria-labelledby="admin-activity-heading">
                    <div class="admin-overview-panel-heading">
                        <div>
                            <div class="eyebrow">LATEST UPDATES</div>
                            <h2 id="admin-activity-heading">Import activity</h2>
                        </div>
                        <span class="admin-overview-heading-note">{{ $activeImportCount }} active</span>
                    </div>
                    @if ($recentImports->isNotEmpty())
                        <ul class="admin-activity-list">
                            @foreach ($recentImports as $activity)
                                @php
                                    $isActive = in_array($activity['status'], ['queued', 'starting', 'running', 'finalizing', 'publishing'], true);
                                    $statusLabel = ucfirst(str_replace('_', ' ', $activity['status']));
                                @endphp
                                <li>
                                    <a class="admin-activity-row" href="{{ $activity['url'] }}">
                                        <span class="admin-activity-main">
                                            <span class="admin-activity-title">{{ $activity['title'] }}</span>
                                            <span class="admin-activity-meta">{{ $activity['type'] }} <span aria-hidden="true">·</span> Updated {{ $activity['updated_at']->diffForHumans() }}</span>
                                            @if ($isActive)
                                                <span class="admin-activity-progress" role="progressbar"
                                                     aria-label="{{ $activity['type'] }} import progress for {{ $activity['title'] }}"
                                                     aria-valuemin="0" aria-valuemax="100"
                                                     aria-valuenow="{{ (int) $activity['progress'] }}">
                                                    <span style="width: {{ (int) $activity['progress'] }}%"></span>
                                                </span>
                                            @endif
                                        </span>
                                        <span class="admin-activity-status admin-activity-status--{{ $activity['status'] }}">{{ $statusLabel }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <div class="admin-activity-empty">
                            <strong>No imports yet</strong>
                            <p>When you add a movie or series, its latest status will appear here.</p>
                        </div>
                    @endif
                </section>

                <aside class="admin-panel admin-operations-panel" aria-labelledby="admin-operations-heading">
                    <div class="eyebrow">OPERATIONS</div>
                    <h2 id="admin-operations-heading">Needs attention</h2>
                    @if (count($importReadiness['missing']) > 0)
                        <ul class="admin-health-list">
                            @foreach ($importReadiness['missing'] as $issue)
                                <li>{{ $issue }}</li>
                            @endforeach
                        </ul>
                    @else
                        <p class="admin-operations-ready">Import tools are ready to use.</p>
                    @endif
                    <div class="admin-operations-links">
                        <a href="{{ route('admin.library.movies.create', ['tab' => 'find']) }}">
                            <span>Movie downloads</span>
                            <strong>{{ $failedMovieImportCount }} failed</strong>
                        </a>
                        <a href="{{ route('admin.library.series.create', ['tab' => 'find']) }}">
                            <span>Series imports</span>
                            <strong>{{ $failedSeriesImportCount }} failed</strong>
                        </a>
                    </div>
                </aside>
            </div>
        </div>
    </div>
@endsection
