@php
    $visibleImports = $imports;
    $activeImports = $imports->whereIn('status', ['queued', 'starting', 'running', 'publishing']);
    $activeDownloadCount = $activeImports->whereIn('status', ['starting', 'running', 'publishing'])->count();
    $queuedDownloadCount = $activeImports->where('status', 'queued')->count();
    $downloadConcurrencyLimit = (int) config('movie_imports.max_concurrent_processes', 4);
    $formatTransferSize = static function (int $bytes): string {
        $megabytes = $bytes / 1048576;

        return $megabytes >= 1024 ? number_format($megabytes / 1024, 2).' GB' : number_format($megabytes, 1).' MB';
    };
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
            <p class="movie-import-empty" data-import-empty @if ($visibleImports->isNotEmpty()) hidden @endif>No recent downloads right now.</p>
            <ul class="movie-import-list" data-source-imports data-status-url="{{ route('admin.library.movies.imports.status') }}">
                @foreach ($visibleImports as $import)
                    @php
                        $progress = (int) ($import->progress_percent ?? 0);
                        $hasTotal = (int) ($import->total_bytes ?? 0) > 0;
                        $isActive = in_array($import->status, ['queued', 'starting', 'running', 'publishing'], true);
                        $isDeterminate = $hasTotal || $import->status === 'publishing';
                        $isIndeterminate = in_array($import->status, ['starting', 'running'], true) && ! $isDeterminate;
                        $downloaded = (int) ($import->downloaded_bytes ?? 0);
                        $progressLabel = $isDeterminate ? $progress.'%' : match ($import->status) {
                            'queued' => 'Queued',
                            'starting' => 'Starting',
                            'publishing' => 'Verifying',
                            'failed' => 'Failed',
                            'cancelled' => 'Canceled',
                            default => $downloaded > 0 ? 'Transfer in progress' : 'Preparing',
                        };
                    @endphp
                    <li class="movie-import-row" data-source-import-id="{{ $import->id }}" data-import-status="{{ $import->status }}">
                        <div class="movie-import-main">
                            <div class="movie-import-heading">
                                <div class="movie-import-title-group">
                                    <strong>{{ $import->title }}</strong>
                                    <small>{{ $import->source_metadata['selected_quality'] ?? 'Quality pending' }}</small>
                                </div>
                                <span class="movie-import-state movie-import-state--{{ $import->status }}" data-import-state>{{ $import->phase ?? ucfirst($import->status) }}</span>
                            </div>
                            <div class="movie-import-progress">
                                <div class="movie-import-progress-heading">
                                    <span data-import-bytes>
                                        @if ($downloaded > 0)
                                            {{ $formatTransferSize($downloaded) }} transferred{{ $hasTotal ? ' / '.$formatTransferSize((int) $import->total_bytes).' total' : ' · total size unknown' }}
                                        @else
                                            {{ match ($import->status) {
                                                'queued' => 'Waiting for a download slot',
                                                'starting' => 'Preparing secure download…',
                                                'publishing' => 'Verifying and saving the movie…',
                                                default => $isActive ? 'Checking the media source…' : ucfirst($import->status),
                                            } }}
                                        @endif
                                    </span>
                                    <strong data-import-percent>{{ $progressLabel }}</strong>
                                </div>
                                <div class="movie-import-progress-track upload-progress-track {{ $isIndeterminate ? 'is-indeterminate' : '' }}" role="progressbar" aria-label="Download progress for {{ $import->title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $isDeterminate ? $progress : 0 }}" aria-valuetext="{{ $isDeterminate ? ($import->phase ?? ucfirst($import->status)).', '.$progress.' percent' : ($downloaded > 0 ? $formatTransferSize($downloaded).' transferred; total size unknown' : ($import->phase ?? ucfirst($import->status))) }}" data-import-track>
                                    <span style="width:{{ $isDeterminate ? $progress : 0 }}%" data-import-bar></span>
                                </div>
                                <small class="movie-import-progress-detail" data-import-progress-detail>
                                    @if ($hasTotal && $downloaded > 0)
                                        {{ $formatTransferSize(max(0, (int) $import->total_bytes - $downloaded)) }} remaining
                                    @elseif ($downloaded > 0)
                                        Transfer is active. The source has not confirmed the full file size yet.
                                    @elseif ($isActive)
                                        {{ match ($import->status) {
                                            'queued' => 'Starts automatically when a download slot is free.',
                                            'starting' => 'The selected video is being checked before transfer.',
                                            'publishing' => 'FFprobe and FFmpeg are verifying the downloaded file.',
                                            default => 'The media source is being checked before transfer.',
                                        } }}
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
                            @if (in_array($import->source, $supportedProviderIds, true))
                                <form method="POST" action="{{ route('admin.library.movies.imports.start', $import) }}" data-import-retry-form @if ($import->status !== 'failed') hidden @endif>
                                    @csrf
                                    <button class="text-button" type="submit">Retry download <span aria-hidden="true">↻</span></button>
                                </form>
                            @endif
                            @if (in_array($import->status, ['queued', 'starting', 'running', 'failed', 'cancelled'], true))
                                <form method="POST" action="{{ route('admin.library.movies.imports.destroy', $import) }}" data-import-cancel-form onsubmit="return confirm('{{ in_array($import->status, ['failed', 'cancelled'], true) ? 'Remove this import?' : 'Cancel and remove this import?' }}')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="text-button movie-import-cancel" type="submit">{{ match ($import->status) {
                                        'failed' => 'Remove failed import',
                                        'cancelled' => 'Remove cancelled import',
                                        default => 'Cancel download',
                                    } }}</button>
                                </form>
                            @endif
                            <a class="text-button" data-import-movie-link href="{{ $import->movie_id ? route('admin.library.movies.show', $import->movie_id) : '#' }}" @if (! $import->movie_id) hidden @endif>Open movie <span aria-hidden="true">→</span></a>
                        </div>
                    </li>
                @endforeach
            </ul>
    </section>
