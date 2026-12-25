@extends('layouts.app')

@section('title', 'Review series import · '.$catalog['title'])

@section('content')
    <div class="page-shell upload-page library-studio-page">
        <a class="back-link" href="{{ route('admin.library.series.create') }}"><span aria-hidden="true">←</span> Series Studio</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · SERIES IMPORT</div>
            <h1>Review <em>{{ $catalog['title'] }}.</em></h1>
            <p>All available non-dubbed 720p episodes will be queued. Existing episode files are not replaced.</p>
        </section>

        <section class="admin-panel series-create-panel">
            <div class="upload-panel-heading">
                <div>
                    <div class="eyebrow">IMPORT PREVIEW</div>
                    <h2>{{ count($catalog['episodes']) }} episodes · {{ max(array_column($catalog['episodes'], 'season_number')) }} seasons</h2>
                    @if (in_array($catalog['original_language'], ['ar', 'ara'], true))
                        <p class="admin-panel-copy">This series is originally Arabic. Embedded subtitle streams will be removed, and no external translation or subtitle will be added.</p>
                    @else
                        <p class="admin-panel-copy">A fresh download link is resolved for each episode. Embedded subtitle streams are removed; matching Arabic subtitles are searched on Subf2m first, with SubDL as a fallback.</p>
                    @endif
                </div>
            </div>
            <ol class="series-import-preview-list">
                @foreach ($catalog['episodes'] as $episode)
                    <li>Season {{ str_pad((string) $episode['season_number'], 2, '0', STR_PAD_LEFT) }} · Episode {{ str_pad((string) $episode['episode_number'], 2, '0', STR_PAD_LEFT) }} · 720p</li>
                @endforeach
            </ol>
            <form method="POST" action="{{ route('admin.library.series.imports.store') }}">
                @csrf
                <input type="hidden" name="candidate" value="{{ $candidateToken }}">
                <button class="button button-primary" type="submit">Import all {{ count($catalog['episodes']) }} episodes <span aria-hidden="true">↓</span></button>
            </form>
        </section>
    </div>
@endsection
