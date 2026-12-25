<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Series;
use App\Support\PosterArtworkGenerator;
use App\Support\SeriesImportProcessInspector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class SeriesAdminController extends Controller
{
    public function edit(Series $series): View
    {
        return view('admin.series.edit', [
            'series' => $series,
        ]);
    }

    public function update(
        Request $request,
        Series $series,
        PosterArtworkGenerator $artworkGenerator,
    ): RedirectResponse {
        $highestEpisodeSeason = (int) ($series->episodes()->max('season_number') ?? 0);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255', Rule::unique('series', 'title')->ignore($series)],
            'description' => ['nullable', 'string', 'max:2000'],
            'season_count' => [
                'required',
                'integer',
                'min:1',
                'max:99',
                function (string $attribute, mixed $value, \Closure $fail) use ($highestEpisodeSeason): void {
                    if ((int) $value < $highestEpisodeSeason) {
                        $fail('The season count cannot be less than the highest existing episode season.');
                    }
                },
            ],
            'is_available' => [
                'required',
                'boolean',
                function (string $attribute, mixed $value, \Closure $fail) use ($series): void {
                    if ($series->slug === 'friends' && ! (bool) $value) {
                        $fail('The Friends series must remain available in the library.');
                    }
                },
            ],
            'poster' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'title.unique' => 'A series with this title is already in your library.',
            'description.max' => 'Series descriptions must be 2,000 characters or fewer.',
            'season_count.integer' => 'The season count must be a whole number.',
            'season_count.min' => 'A series must have at least one season.',
            'season_count.max' => 'Series can have no more than 99 seasons.',
            'poster.image' => 'Choose a valid image for the series poster.',
            'poster.mimes' => 'Series posters must be JPG, PNG, or WebP images.',
            'poster.extensions' => 'Series posters must use a .jpg, .jpeg, .png, or .webp filename.',
            'poster.max' => 'Series posters must be 10 MB or smaller.',
        ]);

        $posterPath = $series->poster_path;
        if (isset($data['poster'])) {
            $contents = file_get_contents($data['poster']->getPathname());
            if ($contents === false) {
                return back()->withInput()->withErrors(['poster' => 'The poster could not be read.']);
            }

            try {
                $posterContents = $artworkGenerator->convertToWebp($contents)['contents'];
            } catch (RuntimeException $exception) {
                return back()->withInput()->withErrors(['poster' => $exception->getMessage()]);
            }

            if (! is_string($posterPath) || strtolower(pathinfo($posterPath, PATHINFO_EXTENSION)) !== 'webp') {
                $posterPath = 'series/'.$series->getKey().'/poster.webp';
            }

            if (! Storage::disk('local')->put($posterPath, $posterContents)) {
                return back()->withInput()->withErrors(['poster' => 'The poster could not be saved.']);
            }
        }

        $description = trim((string) ($data['description'] ?? ''));
        $series->update([
            'title' => trim($data['title']),
            'description' => $description !== '' ? $description : null,
            'season_count' => $data['season_count'],
            'is_available' => (bool) $data['is_available'],
            'poster_path' => $posterPath,
        ]);

        return redirect()
            ->route('admin.library.series.create', ['tab' => 'collection'])
            ->with('status', 'Series updated.');
    }

    public function destroy(Series $series, SeriesImportProcessInspector $processInspector): RedirectResponse
    {
        if ($series->slug === 'friends') {
            return redirect()
                ->route('admin.library.series.create', ['tab' => 'collection'])
                ->with('error', 'The Friends series is required by the library and cannot be deleted.');
        }

        $imports = $series->imports()->get(['id', 'status', 'process_id']);
        $activeStatuses = ['queued', 'starting', 'running', 'finalizing'];
        if ($imports->contains(fn ($import): bool => in_array($import->status, $activeStatuses, true))) {
            return back()->withErrors([
                'series' => 'Cancel the active series import and wait for it to stop before deleting this series.',
            ]);
        }

        foreach ($imports as $import) {
            if ($import->process_id !== null
                && $processInspector->isRunning((int) $import->process_id, (int) $import->id) !== false) {
                return back()->withErrors([
                    'series' => 'A series import is still shutting down. Try deleting this series again shortly.',
                ]);
            }
        }

        $seriesId = (int) $series->getKey();
        $importIds = $imports->modelKeys();
        DB::transaction(function () use ($series): void {
            $series->episodes()->delete();
            $series->delete();
        });

        $disk = Storage::disk('local');
        foreach ($importIds as $importId) {
            $temporaryDirectory = 'series/.imports/'.$importId;
            if ($disk->directoryExists($temporaryDirectory) && ! $disk->deleteDirectory($temporaryDirectory)) {
                Log::error('Series was removed, but its temporary import files could not be deleted.', [
                    'series_id' => $seriesId,
                    'import_id' => $importId,
                ]);

                return redirect()
                    ->route('admin.library.series.create', ['tab' => 'collection'])
                    ->with('error', 'Series removed, but temporary import files could not be deleted. Check application logs.');
            }
        }

        return redirect()
            ->route('admin.library.series.create', ['tab' => 'collection'])
            ->with('status', 'Series and its episodes were removed. Private media files were kept.');
    }
}
