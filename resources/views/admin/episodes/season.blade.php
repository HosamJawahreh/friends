@extends('layouts.app')

@section('title', sprintf('Upload Season %02d', $seasonNumber))

@section('content')
    <div class="page-shell admin-page upload-page">
        <div class="admin-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · SEASON {{ sprintf('%02d', $seasonNumber) }}</div>
                <h1>Season <em>{{ sprintf('%02d', $seasonNumber) }}.</em></h1>
                <p>{{ $episodes->count() }} of {{ $expectedEpisodeCount }} real episodes are available. Upload MP4 files named with S{{ sprintf('%02d', $seasonNumber) }}E##.</p>
            </div>
            <a class="button button-secondary" href="{{ route('admin.episodes.uploads.index') }}"><span aria-hidden="true">←</span> All seasons</a>
        </div>

        @include('admin.episodes.partials.upload-form', ['season' => $seasonNumber])

        <section class="admin-panel uploaded-episodes-panel">
            <div class="uploaded-episodes-heading">
                <div>
                    <div class="eyebrow">INDEXED FROM YOUR FILES</div>
                    <h2>Available episodes <span>{{ $episodes->count() }}</span></h2>
                </div>
                <a class="text-button" href="{{ route('seasons.show', $seasonNumber) }}">View season page <span aria-hidden="true">↗</span></a>
            </div>

            @if ($episodes->isEmpty())
                <div class="upload-empty-state">
                    <span aria-hidden="true">01</span>
                    <p>No episodes uploaded for this season yet. Choose the files above to add your real MP4 episodes.</p>
                </div>
            @else
                <ol class="uploaded-episode-list">
                    @foreach ($episodes as $episode)
                        <li>
                            <span class="uploaded-episode-number">E{{ sprintf('%02d', $episode->episode_number) }}</span>
                            <span class="uploaded-episode-name">{{ $episode->title }}</span>
                            <span class="uploaded-episode-file" title="{{ $episode->filename }}">{{ $episode->filename }}</span>
                            <span class="uploaded-episode-ready">READY</span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>
@endsection
