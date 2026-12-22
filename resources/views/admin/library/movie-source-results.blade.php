@extends('layouts.app')

@section('title', 'Movie Source Search')

@section('content')
    <div class="page-shell upload-page library-studio-page">
        <a class="back-link" href="{{ route('admin.library.movies.create') }}">← Library Studio</a>
        <section class="library-studio-heading">
            <div class="eyebrow">MOVIE SOURCE SEARCH</div>
            <h1>Review <em>results.</em></h1>
            <p>Results for “{{ $query }}”. Confirm the poster and title before importing.</p>
        </section>
        @if ($error)
            <div class="library-studio-status" role="alert" data-diagnostic-id="{{ $diagnosticId }}">
                {{ $error }}
                <small>Diagnostic reference: {{ $diagnosticId }}</small>
            </div>
            <script>
                console.error('Movie source search failed', {
                    diagnosticId: {{ \Illuminate\Support\Js::from($diagnosticId) }},
                    error: {{ \Illuminate\Support\Js::from($error) }},
                });
            </script>
        @endif
        <section class="admin-panel" aria-label="Source status">
            <h2>Source status</h2>
            <ul>
                @foreach ($providerDiagnostics as $provider)
                    <li><strong>{{ $provider['name'] }}</strong>: {{ str_replace('_', ' ', $provider['status']) }}@if (! empty($provider['message'])) — {{ $provider['message'] }}@endif</li>
                @endforeach
            </ul>
        </section>
        @if ($results === [] && $localMovies->isEmpty() && ! $error)<p>No matching movie was found on the available sources.</p>@endif
        <div class="library-studio-column library-studio-single-column">
            @foreach ($localMovies as $movie)
                <section class="admin-panel library-managed-row">
                    <img src="{{ route('movies.poster', $movie) }}" alt="Poster for {{ $movie->title }}" style="width:120px;max-height:180px;object-fit:cover">
                    <div class="library-managed-copy">
                        <strong>{{ $movie->title }}</strong>
                        <small>Already in your library</small>
                        <a class="text-button" href="{{ route('admin.library.movies.show', $movie) }}">View movie →</a>
                    </div>
                </section>
            @endforeach
            @foreach ($results as $result)
                <section class="admin-panel library-managed-row">
                    @if (! empty($result['poster']))<img src="{{ $result['poster'] }}" alt="Poster for {{ $result['title'] }}" style="width:120px;max-height:180px;object-fit:cover" referrerpolicy="no-referrer">@endif
                    <div class="library-managed-copy">
                        <strong>{{ $result['title'] }}</strong>
                        <small>{{ $result['site'] }}</small>
                        @if ($result['duplicate'])
                            <small>Already in the library or import queue</small>
                        @else
                            <form method="POST" action="{{ route('admin.library.movies.import') }}">
                                @csrf
                                <input type="hidden" name="candidate" value="{{ $result['token'] }}">
                                <button type="submit">Import this movie</button>
                            </form>
                        @endif
                    </div>
                </section>
            @endforeach
        </div>
    </div>
@endsection
