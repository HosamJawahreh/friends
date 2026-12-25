@extends('layouts.app')

@section('title', 'Watch history')

@section('content')
    <div class="page-shell watch-history-page">
        <section class="watch-history-heading">
            <div>
                <div class="eyebrow">YOUR RECENTLY WATCHED</div>
                <h1>Watch <em>history.</em></h1>
                <p>Your latest 12 movies and episodes.</p>
            </div>
        </section>

        @if ($history->isEmpty())
            <section class="empty-state">
                <h2>Nothing watched yet</h2>
                <p>Movies and episodes you start will appear here.</p>
            </section>
        @else
            <div class="watch-history-list">
                @foreach ($history as $item)
                    @php
                        $progress = $item['progress'];
                        $duration = (float) ($progress->duration_seconds ?? 0);
                        $percent = $duration > 0 ? min(100, (int) round($progress->position_seconds / $duration * 100)) : 0;
                    @endphp
                    @if ($item['kind'] === 'movie')
                        @php($movie = $item['movie'])
                        @continue($movie === null)
                        <a class="watch-history-row" href="{{ route('movies.show', $movie) }}">
                            <img src="{{ route('movies.poster', ['movie' => $movie, 'library' => 1]) }}" alt="" loading="lazy">
                            <div>
                                <span>MOVIE</span>
                                <strong>{{ $movie->title }}</strong>
                                <small>{{ $percent }}% watched · {{ $item['updated_at']->diffForHumans() }}</small>
                                <i><b style="width: {{ $percent }}%"></b></i>
                            </div>
                        </a>
                    @else
                        @php($episode = $item['episode'])
                        @continue($episode === null)
                        <a class="watch-history-row" href="{{ route('episodes.show', $episode) }}">
                            <img src="{{ route('episodes.poster', $episode) }}" alt="" loading="lazy">
                            <div>
                                <span>{{ $episode->series->title }} · S{{ str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT) }} E{{ str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
                                <strong>{{ $episode->title }}</strong>
                                <small>{{ $percent }}% watched · {{ $item['updated_at']->diffForHumans() }}</small>
                                <i><b style="width: {{ $percent }}%"></b></i>
                            </div>
                        </a>
                    @endif
                @endforeach
            </div>
        @endif
    </div>
@endsection
