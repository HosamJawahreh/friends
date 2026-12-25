@extends('layouts.app')

@section('title', 'Library Studio')

@section('content')
    <div class="page-shell admin-page admin-dashboard-shell">
        @include('admin.partials.sidebar')
        <div class="admin-dashboard-content">
            <section class="admin-heading">
                <div>
                    <div class="eyebrow"><span class="eyebrow-dot"></span> ADMIN OVERVIEW</div>
                    <h1>Welcome <em>back.</em></h1>
                    <p>Manage your private library and monitor media imports.</p>
                </div>
                <a class="button button-secondary" href="{{ route('friends-library.index') }}">View Friends page <span aria-hidden="true">↗</span></a>
            </section>

            @if (session('status'))
                <div class="library-studio-status" role="status">{{ session('status') }}</div>
            @endif

            <section class="admin-stat-grid" aria-label="Library summary">
                <a class="admin-stat-card" href="{{ route('admin.library.movies.create', ['tab' => 'collection']) }}">
                    <span>Movies</span>
                    <strong>{{ $movieCount }}</strong>
                    <small>Available in library</small>
                </a>
                <a class="admin-stat-card" href="{{ route('admin.library.series.create', ['tab' => 'collection']) }}">
                    <span>Series</span>
                    <strong>{{ $seriesCount }}</strong>
                    <small>{{ $episodeCount }} available episodes</small>
                </a>
                <a class="admin-stat-card" href="{{ route('admin.library.series.create', ['tab' => 'find']) }}">
                    <span>Active imports</span>
                    <strong>{{ $activeImportCount }}</strong>
                    <small>{{ $failedImportCount }} failed</small>
                </a>
                <a class="admin-stat-card" href="{{ route('admin.users.index') }}">
                    <span>Accounts</span>
                    <strong>{{ $userCount }}</strong>
                    <small>Family members and admins</small>
                </a>
                <div class="admin-stat-card admin-stat-card--health">
                    <span>System</span>
                    <strong>{{ count($importReadiness['missing']) === 0 ? 'Ready' : 'Attention' }}</strong>
                    <small>{{ count($importReadiness['missing']) === 0 ? 'Imports can run' : count($importReadiness['missing']).' setup issue'.(count($importReadiness['missing']) === 1 ? '' : 's') }}</small>
                </div>
            </section>

            <section class="admin-action-grid" aria-label="Admin shortcuts">
                <a class="admin-action-card" href="{{ route('admin.library.movies.create') }}">
                    <span class="eyebrow">MOVIES</span>
                    <strong>Add or manage movies</strong>
                    <span>Search, upload, edit, and remove movies.</span>
                </a>
                <a class="admin-action-card" href="{{ route('admin.library.series.create') }}">
                    <span class="eyebrow">SERIES</span>
                    <strong>Add or manage series</strong>
                    <span>Import, upload episodes, and edit series.</span>
                </a>
            </section>

            @if (count($importReadiness['missing']) > 0)
                <section class="admin-panel admin-health-panel" aria-labelledby="admin-health-heading">
                    <div>
                        <div class="eyebrow">SYSTEM HEALTH</div>
                        <h2 id="admin-health-heading">Setup needs attention</h2>
                        <ul class="admin-health-list">
                            @foreach ($importReadiness['missing'] as $issue)
                                <li>{{ $issue }}</li>
                            @endforeach
                        </ul>
                    </div>
                </section>
            @endif

            <section class="admin-panel library-studio-overview">
                <div>
                    <div class="eyebrow">COLLECTION</div>
                    <h2>{{ $episodeCount }} available episodes</h2>
                    <p>{{ $movieCount }} movies · {{ $seriesCount }} series</p>
                </div>
                <a class="button button-secondary" href="{{ route('home') }}">Browse library <span aria-hidden="true">↗</span></a>
            </section>
        </div>
    </div>
@endsection
