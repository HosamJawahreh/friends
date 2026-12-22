@if ($imports->isNotEmpty())
    <section class="admin-panel library-managed-panel movie-imports-panel">
        <div class="library-managed-toolbar">
            <h3>Recent downloads</h3>
            <a class="text-button" href="{{ route('admin.library.movies.create') }}">Refresh status ↻</a>
        </div>
        <p class="movie-import-poll-error" data-import-poll-error role="status" hidden></p>
        <ul class="library-managed-list" data-source-imports data-status-url="{{ route('admin.library.movies.imports.status') }}">
            @foreach ($imports as $import)
                <li class="library-managed-row" data-source-import-id="{{ $import->id }}" data-import-status="{{ $import->status }}">
                    <span class="library-managed-copy">
                        <strong>{{ $import->title }}</strong>
                        <small>{{ $import->source }} · <span data-import-phase>{{ $import->phase ?? ucfirst($import->status) }}</span></small>
                        <span class="upload-overall" style="display:block;margin-top:8px">
                            <span class="upload-overall-heading">
                                <span data-import-bytes>{{ $import->downloaded_bytes ? number_format($import->downloaded_bytes / 1048576, 1).' MB downloaded' : match ($import->status) { 'starting' => 'Starting direct download...', 'queued' => 'Waiting to start', 'failed' => 'Download failed', 'complete' => 'Download complete', 'publishing' => 'Saving to library', default => 'Preparing download' } }}</span>
                                <strong data-import-percent>{{ $import->progress_percent ?? 0 }}%</strong>
                            </span>
                            <span class="upload-progress-track" role="progressbar" aria-label="Import progress for {{ $import->title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $import->progress_percent ?? 0 }}"><span style="width:{{ $import->progress_percent ?? 0 }}%" data-import-bar></span></span>
                        </span>
                        <small data-import-error>{{ $import->error }}</small>
                        <small data-import-start-warning>@if ($import->status === 'starting' && $import->updated_at->lt(now()->subMinutes(2))) The direct download request did not start. Try again. @endif</small>
                    </span>
                    <span class="movie-import-actions">
                        <form method="POST" action="{{ route('admin.library.movies.imports.start', $import) }}" data-import-start-form @if (! in_array($import->status, ['queued', 'failed'], true) && ! ($import->status === 'starting' && $import->updated_at->lt(now()->subMinutes(2)))) hidden @endif>
                            @csrf
                            <button class="text-button" type="submit">{{ $import->status === 'failed' ? 'Retry download' : 'Download now' }} →</button>
                        </form>
                        @if (in_array($import->status, ['queued', 'starting', 'running', 'failed'], true))
                            <form method="POST" action="{{ route('admin.library.movies.imports.destroy', $import) }}" data-import-cancel-form onsubmit="return confirm('{{ $import->status === 'failed' ? 'Remove this failed import?' : 'Cancel and remove this import?' }}')">
                                @csrf
                                @method('DELETE')
                                <button class="text-button movie-import-cancel" type="submit">{{ $import->status === 'failed' ? 'Remove failed import' : 'Cancel import' }}</button>
                            </form>
                        @endif
                        <a class="text-button" data-import-movie-link href="{{ $import->movie_id ? route('admin.library.movies.show', $import->movie_id) : '#' }}" @if (! $import->movie_id) hidden @endif>View →</a>
                    </span>
                </li>
            @endforeach
        </ul>
    </section>
@endif
