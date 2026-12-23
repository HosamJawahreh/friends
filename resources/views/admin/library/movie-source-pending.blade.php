@extends('layouts.app')

@section('title', 'Aflaam task · Movie studio')

@section('content')
    <div class="page-shell upload-page library-studio-page source-results-page">
        <a class="back-link" href="{{ route('admin.library.movies.create') }}">← Movie studio</a>
        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> AFLAAM {{ strtoupper($task->operation) }}</div>
            <h1>{{ $task->operation === 'search' ? 'Searching Aflaam.' : 'Resolving download.' }}</h1>
            <p>{{ $task->operation === 'search' ? 'Searching “'.$query.'” on the Oracle browser worker.' : 'Oracle is resolving a fresh download URL. FFprobe will verify the media before import.' }}</p>
        </section>
        <section class="admin-panel source-provider-panel" aria-live="polite">
            <div class="eyebrow">TASK STATUS</div>
            <h2 data-task-status>Queued</h2>
            <p data-task-message>The task is queued and the Oracle worker is being checked.</p>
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
            const startedAt = Date.now();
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
                        status.textContent = 'Completed';
                        if (task.operation === 'search') {
                            message.textContent = 'Aflaam search results are ready.';
                            window.location.assign(successUrl);
                        } else {
                            message.textContent = 'Import accepted. FFprobe and FFmpeg are processing it in the library queue.';
                            window.setTimeout(() => window.location.assign(successUrl), 900);
                        }
                        return;
                    }
                    if (task.status === 'failed') {
                        stopped = true;
                        status.textContent = 'Failed';
                        message.textContent = task.error_message || 'The Oracle worker could not complete this task. Retry the search.';
                        link.href = searchUrl;
                        link.hidden = false;
                        return;
                    }
                    if (task.status === 'queued' && !task.worker_online && Date.now() - startedAt > 15000) {
                        status.textContent = 'Oracle worker offline';
                        message.textContent = 'Laravel queued the task, but no recent Oracle heartbeat arrived. Check friends-aflaam-worker.service and its Laravel URL/token.';
                    } else if (Date.now() - startedAt > 240000) {
                        status.textContent = 'Timed out';
                        message.textContent = 'This task is taking longer than expected. It remains available for lease recovery; inspect worker logs before retrying.';
                        link.href = searchUrl;
                        link.hidden = false;
                    } else if (task.status === 'running') {
                        const phases = {
                            claiming: ['Oracle worker processing', 'Oracle has claimed this task.'],
                            searching_aflaam: ['Searching Aflaam', 'Oracle is searching Aflaam now.'],
                            returning_results: ['Returning results', 'Oracle found Aflaam results and is sending them to Laravel.'],
                            resolving_download: ['Resolving download', 'Oracle is resolving a fresh Aflaam download.'],
                        };
                        const current = phases[task.phase] || ['Oracle worker processing', 'Oracle has claimed this task.'];
                        status.textContent = current[0];
                        message.textContent = current[1];
                    } else {
                        status.textContent = 'Queued';
                        message.textContent = 'Waiting for the continuously polling Oracle worker.';
                    }
                } catch {
                    status.textContent = 'Reconnecting';
                    message.textContent = 'Task status is temporarily unavailable. The Oracle worker can continue processing.';
                }
                window.setTimeout(poll, 750);
            }

            poll();
        })();
    </script>
@endsection
