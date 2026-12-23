<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\MovieSourceTask;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OracleMovieImportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'task_id' => ['required', 'uuid'],
            'attempt' => ['required', 'integer', 'min:1'],
            'existing_import_id' => ['nullable', 'integer', 'min:1'],
            'provider' => ['required', 'string', 'in:Aflaam'],
            'external_id' => ['required', 'string', 'max:100'],
            'source_url' => ['required', 'string', 'url', 'max:2048'],
            'title' => ['required', 'string', 'min:1', 'max:255'],
            'original_title' => ['nullable', 'string', 'max:255'],
            'year' => ['nullable', 'integer', 'min:1870', 'max:'.((int) date('Y') + 5)],
            'description' => ['nullable', 'string', 'max:5000'],
            'poster_url' => ['nullable', 'string', 'url', 'max:2048'],
            'genres' => ['sometimes', 'array', 'max:30'],
            'genres.*' => ['string', 'max:100'],
            'director' => ['sometimes', 'array', 'max:30'],
            'director.*' => ['string', 'max:255'],
            'writers' => ['sometimes', 'array', 'max:30'],
            'writers.*' => ['string', 'max:255'],
            'cast' => ['sometimes', 'array', 'max:100'],
            'cast.*' => ['string', 'max:255'],
            'imdb_rating' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'original_language' => ['nullable', 'string', 'max:100'],
            'subtitle_languages' => ['sometimes', 'array', 'max:10'],
            'subtitle_languages.*' => ['string', 'max:100'],
            'selected_quality' => ['required', 'string', 'regex:/^\d{3,4}p$/'],
            'server' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9.-]+$/'],
            'filename' => ['required', 'string', 'max:255', 'not_regex:~[\\/\x00-\x1F]~u'],
            'fresh_media_url' => ['required', 'string', 'url', 'max:4096'],
            'download_referer' => ['required', 'string', 'url', 'max:2048'],
            'user_agent' => ['required', 'string', 'max:1024', 'not_regex:/[\r\n]/'],
            'content_length' => ['required', 'integer', 'min:10000000', 'max:2147483648'],
            'supports_range' => ['required', 'accepted'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:128', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'cookie' => ['nullable', 'string', 'max:4096', 'not_regex:/[\r\n]/'],
            'cookie_host' => ['nullable', 'string', 'max:253'],
        ]);

        $this->assertAllowedUrl($data['source_url'], config('movie_imports.provider_hosts', []), 'source_url', '/^\/movie\/\d+\/[a-z0-9-]+\/?$/iu');
        $mediaHost = $this->assertAllowedUrl($data['fresh_media_url'], config('movie_imports.authorized_media_hosts', []), 'fresh_media_url');
        $refererHost = $this->assertAllowedUrl($data['download_referer'], [
            ...config('movie_imports.provider_hosts', []),
            ...config('movie_imports.authorized_media_hosts', []),
        ], 'download_referer');
        if (strtolower($data['server']) !== $mediaHost) {
            throw ValidationException::withMessages(['server' => 'The selected download server does not match the media URL host.']);
        }
        if (isset($data['poster_url'])) {
            $this->assertAllowedUrl($data['poster_url'], ['aflaam.com'], 'poster_url');
        }
        if (isset($data['cookie']) && $data['cookie'] !== '') {
            if (($data['cookie_host'] ?? null) !== $mediaHost) {
                throw ValidationException::withMessages(['cookie_host' => 'Cookies must be scoped to the media destination host.']);
            }
        } elseif (isset($data['cookie_host'])) {
            throw ValidationException::withMessages(['cookie_host' => 'A cookie destination is only valid when cookies are provided.']);
        }
        if (! in_array($refererHost, ['aflaam.com', ...config('movie_imports.authorized_media_hosts', [])], true)) {
            throw ValidationException::withMessages(['download_referer' => 'The Aflaam download referer is not approved.']);
        }

        $task = MovieSourceTask::query()->where('task_id', $data['task_id'])
            ->where('operation', 'resolve')->where('status', 'running')->firstOrFail();
        if ($task->attempts !== (int) $data['attempt'] || $task->lease_expires_at?->isPast()
            || ($task->request_payload['source_url'] ?? null) !== $data['source_url']) {
            abort(409, 'This Oracle import-resolution lease has expired or was replaced.');
        }
        if (isset($data['existing_import_id'])
            && (int) ($task->request_payload['existing_import_id'] ?? 0) !== (int) $data['existing_import_id']) {
            abort(409, 'This Oracle import task does not match the requested library import.');
        }

        $userId = config('movie_imports.oracle_import_user_id');
        if (! is_numeric($userId) || ! User::query()->whereKey((int) $userId)->exists()) {
            return response()->json(['message' => 'The movie import owner is not configured.'], 503);
        }

        $displayTitle = trim($data['title']);
        if (isset($data['year']) && ! preg_match('/\b'.preg_quote((string) $data['year'], '/').'\b/u', $displayTitle)) {
            $displayTitle .= ' ('.$data['year'].')';
        }
        $sourceMetadata = array_filter([
            'oracle_task_id' => $data['task_id'],
            'external_id' => $data['external_id'],
            'original_title' => trim($data['original_title'] ?? $data['title']),
            'year' => isset($data['year']) ? (string) $data['year'] : null,
            'genres' => $data['genres'] ?? [],
            'director' => $data['director'] ?? [],
            'writers' => $data['writers'] ?? [],
            'cast' => $data['cast'] ?? [],
            'imdb_rating' => $data['imdb_rating'] ?? null,
            'original_language' => $data['original_language'] ?? null,
            'subtitle_languages' => $data['subtitle_languages'] ?? [],
            'selected_provider' => 'Aflaam',
            'selected_quality' => $data['selected_quality'],
            'selected_server' => $mediaHost,
            'selected_filename' => $data['filename'],
        ], static fn (mixed $value): bool => $value !== null);

        try {
            [$import, $created] = DB::transaction(function () use ($data, $displayTitle, $sourceMetadata, $userId): array {
                $existing = MovieImport::query()->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    if (isset($data['existing_import_id']) && $existing->getKey() !== (int) $data['existing_import_id']) {
                        abort(409, 'The retry payload does not match the existing import.');
                    }
                    if (in_array($existing->status, ['failed', 'starting'], true)) {
                        $existing->update([
                            'title' => $displayTitle,
                            'description' => trim(strip_tags((string) ($data['description'] ?? ''))),
                            'source' => 'Aflaam',
                            'source_url' => $data['source_url'],
                            'poster_url' => $data['poster_url'] ?? null,
                            'source_metadata' => $sourceMetadata,
                            'status' => 'queued',
                            'phase' => 'Queued',
                            'progress_percent' => 0,
                            'downloaded_bytes' => 0,
                            'error' => null,
                        ]);

                        return [$existing, true];
                    }

                    return [$existing, false];
                }

                $import = MovieImport::query()->create([
                    'user_id' => (int) $userId,
                    'title' => $displayTitle,
                    'description' => trim(strip_tags((string) ($data['description'] ?? ''))),
                    'source' => 'Aflaam',
                    'source_url' => $data['source_url'],
                    'poster_url' => $data['poster_url'] ?? null,
                    'source_metadata' => $sourceMetadata,
                    'idempotency_key' => $data['idempotency_key'],
                    'status' => 'queued',
                ]);

                return [$import, true];
            });
        } catch (QueryException $exception) {
            $import = MovieImport::query()->where('idempotency_key', $data['idempotency_key'])->first();
            if (! $import) {
                throw $exception;
            }
            $created = false;
        }

        if ($created) {
            ImportMovie::dispatch($import->getKey(), false, [
                'url' => $data['fresh_media_url'],
                'quality' => $data['selected_quality'],
                'server' => $mediaHost,
                'filename' => $data['filename'],
                'referer' => $data['download_referer'],
                'user_agent' => $data['user_agent'],
                'content_length' => (int) $data['content_length'],
                'supports_range' => true,
                ...((isset($data['cookie']) && $data['cookie'] !== '') ? [
                    'cookie' => $data['cookie'],
                    'cookie_host' => $mediaHost,
                ] : []),
            ])->onConnection('background');
        }

        return response()->json([
            'task_id' => $data['task_id'],
            'import_id' => $import->getKey(),
            'accepted' => true,
            'queue_status' => $import->status,
            'duplicate' => ! $created,
        ], $created ? 202 : 200)->header('Cache-Control', 'no-store, private');
    }

    /** @param list<string> $allowedHosts */
    private function assertAllowedUrl(string $value, array $allowedHosts, string $field, ?string $pathPattern = null): string
    {
        $url = parse_url($value);
        $host = strtolower((string) ($url['host'] ?? ''));
        $allowed = is_array($url)
            && strtolower((string) ($url['scheme'] ?? '')) === 'https'
            && ! isset($url['user'])
            && ! isset($url['pass'])
            && ! isset($url['port'])
            && collect($allowedHosts)->contains(fn (string $allowedHost): bool => $host === strtolower($allowedHost)
                || str_ends_with($host, '.'.strtolower($allowedHost)))
            && ($pathPattern === null || preg_match($pathPattern, (string) ($url['path'] ?? '')) === 1);

        if (! $allowed) {
            throw ValidationException::withMessages([$field => 'The URL host is not approved.']);
        }

        return $host;
    }
}
