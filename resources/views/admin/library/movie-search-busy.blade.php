@extends('layouts.app')

@section('title', 'Movie Search In Progress')

@section('content')
    <div class="page-shell upload-page library-studio-page source-results-page">
        <section class="library-studio-heading source-results-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> SOURCE SEARCH</div>
            <div class="source-results-heading-row">
                <div>
                    <h1>Search <em>in progress.</em></h1>
                    <p lang="ar" dir="rtl">{{ $message }}</p>
                </div>
                <a class="source-results-search-link" href="{{ route('admin.library.movies.create') }}">
                    Return to Movie Studio <span aria-hidden="true">→</span>
                </a>
            </div>
        </section>
    </div>
@endsection
