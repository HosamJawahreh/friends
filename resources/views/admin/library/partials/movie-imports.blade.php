@if ($imports->isNotEmpty())
    @php
        $activeDownloadCount = $imports->whereIn('status', ['starting', 'running', 'publishing'])->count();
        $queuedDownloadCount = $imports->where('status', 'queued')->count();
        $downloadConcurrencyLimit = (int) config('movie_imports.max_concurrent_processes', 4);
    @endphp
    <section class="admin-panel library-managed-panel movie-imports-panel" aria-labelledby="movie-imports-title">
        <div class="library-managed-toolbar movie-imports-toolbar">
            <div>
                <div class="eyebrow">LIBRARY TRANSFERS</div>
                <h2 id="movie-imports-title">Recent downloads</h2>
            </div>
            <button class="text-button movie-import-refresh" type="button" data-import-refresh>Refresh status <span aria-hidden="true">↻</span></button>
        </div>
        <p class="movie-import-capacity" data-import-capacity>{{ $activeDownloadCount }} of {{ $downloadConcurrencyLimit }} download slots in use{{ $queuedDownloadCount > 0 ? ' · '.$queuedDownloadCount.' waiting' : '' }}</p>
        <p class="movie-import-poll-error" data-import-poll-error role="status" hidden></p>
        <ul class="movie-import-list" data-source-imports data-status-url="{{ route('admin.library.movies.imports.status') }}">
            @foreach ($imports as $import)
                @php
                    $progress = (int) ($import->progress_percent ?? 0);
                    $hasTotal = (int) ($import->total_bytes ?? 0) > 0;
                    $isActive = in_array($import->status, ['queued', 'starting', 'running', 'publishing'], true);
                    $downloaded = (int) ($import->downloaded_bytes ?? 0);
                @endphp
                <li class="movie-import-row" data-source-import-id="{{ $import->id }}" data-import-status="{{ $import->status }}">
                    <div class="movie-import-main">
                        <div class="movie-import-heading">
                            <div class="movie-import-title-group">
                                <strong>{{ $import->title }}</strong>
                                <small>{{ $import->source }} <span aria-hidden="true">·</span> {{ $import->source_metadata['selected_quality'] ?? 'Quality pending' }}</small>
                            </div>
                            <span class="movie-import-state movie-import-state--{{ $import->status }}" data-import-state>{{ $import->phase ?? ucfirst($import->status) }}</span>
                        </div>
                        <div class="movie-import-progress">
                            <div class="movie-import-progress-heading">
                                <span data-import-bytes>
                                    @if ($downloaded > 0)
                                        {{ number_format($downloaded / 1048576, 1) }} MB{{ $hasTotal ? ' / '.number_format($import->total_bytes / 1048576, 1).' MB' : ' downloaded' }}
                                    @else
                                        {{ $isActive ? 'Preparing secure download…' : ucfirst($import->status) }}
                                    @endif
                                </span>
                                <strong data-import-percent>{{ $progress > 0 || $hasTotal || $import->status === 'complete' ? $progress.'%' : ($isActive ? 'Working' : $progress.'%') }}</strong>
                            </div>
                            <div class="movie-import-progress-track upload-progress-track {{ $isActive && $progress === 0 && $downloaded === 0 ? 'is-indeterminate' : '' }}" role="progressbar" aria-label="Download progress for {{ $import->title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}" aria-valuetext="{{ $import->phase ?? ucfirst($import->status) }}{{ $hasTotal ? ', '.$progress.' percent' : '' }}" data-import-track>
                                <span style="width:{{ $progress }}%" data-import-bar></span>
                            </div>
                            <small class="movie-import-progress-detail" data-import-progress-detail>
                                @if ($hasTotal && $downloaded > 0)
                                    {{ number_format(max(0, $import->total_bytes - $downloaded) / 1048576, 1) }} MB remaining
                                @elseif ($downloaded > 0)
                                    Download size is being confirmed
                                @elseif ($isActive)
                                    The server is checking the selected video before downloading.
                                @elseif ($import->status === 'failed')
                                    Download failed. Review the message below for details.
                                @else
                                    {{ $import->error ?: ucfirst($import->status) }}
                                @endif
                            </small>
                        </div>
                        <p class="movie-import-error" data-import-error>{{ $import->error }}</p>
                    </div>
                    <div class="movie-import-actions">
                        @if ($import->source === 'QFilm')
                            <form method="POST" action="{{ route('admin.library.movies.imports.start', $import) }}" data-import-retry-form @if ($import->status !== 'failed') hidden @endif>
                                @csrf
                                <button class="text-button" type="submit">Retry download <span aria-hidden="true">↻</span></button>
                            </form>
                        @endif
                        @if (in_array($import->status, ['queued', 'starting', 'running', 'failed'], true))
                            <form method="POST" action="{{ route('admin.library.movies.imports.destroy', $import) }}" data-import-cancel-form onsubmit="return confirm('{{ $import->status === 'failed' ? 'Remove this failed import?' : 'Cancel and remove this import?' }}')">
                                @csrf
                                @method('DELETE')
                                <button class="text-button movie-import-cancel" type="submit">{{ $import->status === 'failed' ? 'Remove failed import' : 'Cancel download' }}</button>
                            </form>
                        @endif
                        <a class="text-button" data-import-movie-link href="{{ $import->movie_id ? route('admin.library.movies.show', $import->movie_id) : '#' }}" @if (! $import->movie_id) hidden @endif>Open movie <span aria-hidden="true">→</span></a>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif
