@extends('layouts.app')

@section('title', 'Upload episodes')

@section('content')
    <div class="page-shell admin-page upload-page">
        <div class="admin-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · ADMIN</div>
                <h1>Episode <em>uploads.</em></h1>
                <p>Choose a season to add episodes there, or upload files for any season in one queue. Only real MP4 files are indexed.</p>
            </div>
            <a class="button button-secondary" href="{{ route('home') }}">Back to library <span aria-hidden="true">←</span></a>
        </div>

        @include('admin.episodes.partials.upload-form', ['season' => null])

        <section class="upload-seasons-section" aria-labelledby="upload-seasons-heading">
            <div class="section-heading upload-seasons-heading">
                <div>
                    <div class="eyebrow">YOUR EPISODE LIBRARY</div>
                    <h2 id="upload-seasons-heading">Browse by season</h2>
                </div>
                <span class="upload-library-note">Only uploaded episodes appear here</span>
            </div>

            <div class="upload-season-grid">
                @foreach ($seasons as $season)
                    <a class="upload-season-card" href="{{ route('admin.episodes.uploads.season', $season['number']) }}">
                        <span class="upload-season-label">SEASON {{ sprintf('%02d', $season['number']) }}</span>
                        <strong>{{ $season['available'] }}<span> / {{ $season['expected'] }} episodes</span></strong>
                        <span class="upload-progress-track" role="progressbar" aria-label="Season {{ $season['number'] }} episode availability" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $season['percentage'] }}">
                            <span style="width: {{ $season['percentage'] }}%"></span>
                        </span>
                        <span class="upload-season-action">Manage season <span aria-hidden="true">→</span></span>
                    </a>
                @endforeach
            </div>
        </section>
    </div>
@endsection
