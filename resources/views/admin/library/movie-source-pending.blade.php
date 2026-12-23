<div>
    <!-- Walk as if you are kissing the Earth with your feet. - Thich Nhat Hanh -->
</div>
@extends('layouts.app')

@section('title', 'Aflaam task · Movie studio')

@section('content')
    <div class="page-shell upload-page library-studio-page source-results-page">
        <a class="back-link" href="{{ route('admin.library.movies.create') }}">← Movie studio</a>
        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> AFLAAM {{ strtoupper($task->operation) }}</div>
            <h1>{{ $task->operation === 'search' ? 'Searching Aflaam.' : 'Resolving download.' }}</h1>
            <p>{{ $task->operation === 'search' ? 'Searching “'.$query.'” on the Oracle browser worker.' : 'Oracle is resolving a fresh download URL. The file will be checked by FFprobe before import.' }}</p>
        </section>

        <section class="admin-panel source-provider-panel" aria-live="polite">
            <div class="eyebrow">TASK STATUS</div>
            <h2 data-task-status>Waiting for Oracle</h2>
            <p data-task-message>The task is queued. This page will update automatically.</p>
            <a data-task-link href="{{ $searchUrl }}" hidden>Return to Movie Studio →</a>
        </section>
    </div>
    <script>
        (() => {
            const statusUrl = {{ \Illuminate\Support\Js::from($statusUrl) }};
            const searchUrl = {{ \Illuminate\Support\Js::from($searchUrl) }};
            const successUrl = {{ \Illuminate\Support\Js::from($successUrl) }};
            const status = document.querySelector('[data-task-status]');
            const message = document.querySelector('[data-task-message]');
            const link = document.querySelector('[data-task-link]');
            let stopped = false;

            async function poll() {
                if (stopped) return;
                try {
                    const response = await fetch(statusUrl, {
                        headers: { Accept: 'application/json' },
                        cache: 'no-store',
                        credentials: 'same-origin',
                    });
                    if (!response.ok) throw new Error('Task status request failed.');
                    const task = await response.json();
                    if (task.status === 'completed') {
                        stopped = true;
                        status.textContent = 'Complete';
                        if (task.operation === 'search') {
                            message.textContent = 'Aflaam search is ready.';
                            window.location.assign(successUrl);
                        } else {
                            message.textContent = 'The import was accepted. FFprobe and FFmpeg are running in the Friends Library import queue.';
                            link.href = successUrl;
                            link.hidden = false;
                            window.setTimeout(() => window.location.assign(successUrl), 900);
                        }
                        return;
                    }
                    if (task.status === 'failed') {
                        stopped = true;
                        status.textContent = 'Could not complete';
                        message.textContent = task.error_message || 'The Oracle worker could not complete this task. You can retry.';
                        link.href = searchUrl;
                        link.hidden = false;
                        return;
                    }
                    status.textContent = task.status === 'running' ? 'Oracle is working' : 'Waiting for Oracle';
                    message.textContent = task.status === 'running'
                        ? 'Aflaam is being checked through the Oracle browser session.'
                        : 'The task is queued. This page will update automatically.';
                } catch {
                    status.textContent = 'Reconnecting';
                    message.textContent = 'The task status is temporarily unavailable. The worker can still continue.';
                }
                window.setTimeout(poll, 2000);
            }

            poll();
        })();
    </script>
@endsection
