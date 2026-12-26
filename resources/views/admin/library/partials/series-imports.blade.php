<section class="admin-panel library-managed-panel movie-imports-panel series-imports-panel" aria-labelledby="series-imports-title">
    <div class="library-managed-toolbar movie-imports-toolbar">
        <div>
            <div class="eyebrow">SERIES TRANSFERS</div>
            <h2 id="series-imports-title">Series downloads</h2>
        </div>
        <button class="text-button" type="button" data-series-import-refresh>Refresh status <span aria-hidden="true">↻</span></button>
    </div>
    <p class="movie-import-poll-error" data-series-import-poll-error role="status" hidden></p>
    <p class="movie-import-empty" data-series-import-empty @if ($seriesImports->isNotEmpty()) hidden @endif>No active downloads or unresolved subtitle issues.</p>
    <ul class="movie-import-list" data-series-imports data-status-url="{{ route('admin.library.series.imports.status') }}">
        @foreach ($seriesImports as $import)
            @php
                $isActive = in_array($import->status, ['queued', 'starting', 'running', 'finalizing'], true);
                $progress = (int) $import->progress_percent;
                $canRetrySubtitles = $import->canRetrySubtitles();
                $canRemove = in_array($import->status, ['partial', 'failed', 'cancelled'], true)
                    || ($import->status === 'complete' && $canRetrySubtitles);
                $itemsBySeason = $import->items->groupBy('season_number');
            @endphp
            <li class="movie-import-row" data-series-import-id="{{ $import->id }}" data-import-status="{{ $import->status }}">
                <div class="movie-import-main">
                    <div class="movie-import-heading">
                        <div class="movie-import-title-group">
                            <strong>{{ $import->title }}</strong>
                            <small data-series-import-count>{{ $import->completed_episodes }} of {{ $import->total_episodes }} episodes complete</small>
                        </div>
                        <span class="movie-import-state movie-import-state--{{ $import->status }}" data-series-import-state>{{ $import->phase ?? ucfirst($import->status) }}</span>
                    </div>
                    <div class="movie-import-progress">
                        <div class="movie-import-progress-heading">
                            <span data-series-import-current>
                                @if ($import->current_season_number && $import->current_episode_number)
                                    Season {{ str_pad((string) $import->current_season_number, 2, '0', STR_PAD_LEFT) }} · Episode {{ str_pad((string) $import->current_episode_number, 2, '0', STR_PAD_LEFT) }}
                                @else
                                    {{ $import->phase ?? ucfirst($import->status) }}
                                @endif
                            </span>
                            <strong data-series-import-percent>{{ $progress }}%</strong>
                        </div>
                        <div class="movie-import-progress-track upload-progress-track {{ $isActive && $progress < 1 ? 'is-indeterminate' : '' }}" role="progressbar" aria-label="Series import progress for {{ $import->title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}" data-series-import-track>
                            <span style="width:{{ $progress }}%" data-series-import-bar></span>
                        </div>
                        <small class="movie-import-progress-detail" data-series-import-transfer>
                            @if ($import->downloaded_bytes > 0)
                                {{ number_format($import->downloaded_bytes / 1048576, 1) }} MB transferred
                                @if ($import->total_bytes)
                                    of {{ number_format($import->total_bytes / 1048576, 1) }} MB
                                @endif
                            @endif
                        </small>
                        <small class="movie-import-progress-detail" data-series-import-error>{{ $import->error }}</small>
                    </div>
                    <div class="series-import-episodes" data-series-import-items>
                        @foreach ($itemsBySeason as $seasonNumber => $seasonItems)
                            <section class="series-import-season" aria-label="Season {{ $seasonNumber }} episodes">
                                <div class="series-import-season-heading">
                                    <h3>Season {{ str_pad((string) $seasonNumber, 2, '0', STR_PAD_LEFT) }}</h3>
                                    <span>{{ $seasonItems->count() }} episodes</span>
                                </div>
                                <ul class="series-import-episode-grid">
                                    @foreach ($seasonItems as $item)
                                        @php
                                            $subtitleLabel = match ($item->subtitle_status) {
                                                'attached' => 'Arabic subtitles added',
                                                'no_match' => 'No Arabic subtitles matched this release',
                                                'not_configured' => 'Subtitle provider not configured',
                                                'unavailable' => 'Subtitle provider unavailable',
                                                'dismissed' => 'Subtitle issue marked complete',
                                                'skipped_arabic_source' => 'Arabic source; subtitle search skipped',
                                                default => null,
                                            };
                                        @endphp
                                        <li
                                            class="series-import-episode"
                                            data-series-import-item="{{ sprintf('s%02de%02d', $item->season_number, $item->episode_number) }}"
                                            data-episode-status="{{ $item->status }}"
                                        >
                                            <div class="series-import-episode-heading">
                                                <span class="series-import-episode-number">S{{ str_pad((string) $item->season_number, 2, '0', STR_PAD_LEFT) }} · E{{ str_pad((string) $item->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
                                                <span class="series-import-episode-status" data-series-import-item-state>{{ $item->phase ?? ucfirst($item->status) }}</span>
                                            </div>
                                            <span class="series-import-episode-title" data-series-import-item-title>{{ $item->title }}</span>
                                            @if ($item->status === 'running' && ($item->downloaded_bytes > 0 || $item->total_bytes > 0))
                                                <span class="series-import-episode-download" data-series-import-item-download>
                                                    {{ number_format($item->downloaded_bytes / 1048576, 1) }} MB
                                                    @if ($item->total_bytes)
                                                        of {{ number_format($item->total_bytes / 1048576, 1) }} MB
                                                    @endif
                                                </span>
                                            @else
                                                <span class="series-import-episode-download" data-series-import-item-download hidden></span>
                                            @endif
                                            <span class="series-import-episode-subtitle" data-series-import-subtitle-status @if (! $subtitleLabel) hidden @endif>{{ $subtitleLabel }}</span>
                                            <span class="series-import-episode-error" data-series-import-item-error @if (! $item->error) hidden @endif>{{ $item->error }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endforeach
                    </div>
                </div>
                <div class="movie-import-actions">
                    @can('manage-users')
                        <form method="POST" action="{{ route('admin.library.series.imports.refresh-poster', $import) }}">
                            @csrf
                            <button class="text-button" type="submit">Refresh official metadata &amp; poster <span aria-hidden="true">↻</span></button>
                        </form>
                    @endcan
                    <form method="POST" action="{{ route('admin.library.series.imports.retry-subtitles', $import) }}" data-series-import-retry-subtitles @if (! $canRetrySubtitles) hidden @endif>
                        @csrf
                        <button class="text-button" type="submit">Retry missing Arabic subtitles <span aria-hidden="true">↻</span></button>
                    </form>
                    <form method="POST" action="{{ route('admin.library.series.imports.mark-subtitles-reviewed', $import) }}" data-series-import-mark-subtitles @if (! $canRetrySubtitles) hidden @endif>
                        @csrf
                        <button class="text-button" type="submit">Mark subtitle issues complete</button>
                    </form>
                    <form method="POST" action="{{ route('admin.library.series.imports.retry', $import) }}" data-series-import-retry @if (! in_array($import->status, ['partial', 'failed'], true) || ! $import->items->contains(fn ($item) => $item->status === 'failed')) hidden @endif>
                        @csrf
                        <button class="text-button" type="submit">Retry failed episodes <span aria-hidden="true">↻</span></button>
                    </form>
                    <form method="POST" action="{{ route('admin.library.series.imports.destroy', $import) }}" data-series-import-cancel @if (! $isActive) hidden @endif onsubmit="return confirm('Cancel this series import?')">
                        @csrf
                        @method('DELETE')
                        <button class="text-button movie-import-cancel" type="submit">Cancel import</button>
                    </form>
                    <form method="POST" action="{{ route('admin.library.series.imports.destroy', $import) }}" data-series-import-remove @if (! $canRemove) hidden @endif onsubmit="return confirm('Remove this import record and its temporary files? Completed episodes and the series will remain in the library.')">
                        @csrf
                        @method('DELETE')
                        <button class="text-button movie-import-cancel" type="submit">Remove import</button>
                    </form>
                </div>
            </li>
        @endforeach
    </ul>
</section>
