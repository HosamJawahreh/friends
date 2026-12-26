<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin\LibraryController;
use App\Http\Controllers\Admin\MovieAdminController;
use App\Http\Controllers\Admin\MovieImportController;
use App\Http\Controllers\Admin\MovieImportStatusController;
use App\Http\Controllers\Admin\MoviePreparationController;
use App\Http\Controllers\Admin\MovieUploadController;
use App\Http\Controllers\Admin\MovieUploadSessionController;
use App\Http\Controllers\Admin\SeriesAdminController;
use App\Http\Controllers\Admin\SeriesEpisodeUploadSessionController;
use App\Http\Controllers\Admin\SeriesImportController;
use App\Http\Controllers\Admin\SeriesUploadController;
use App\Http\Controllers\Admin\UserActivityReportController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\EmbeddedSubtitleController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MovieController;
use App\Http\Controllers\MovieProgressController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\SeriesController;
use App\Http\Controllers\SubtitleSearchController;
use App\Http\Controllers\SubtitleTrackController;
use App\Http\Controllers\WatchHistoryController;
use App\Http\Controllers\WatchProgressController;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureUserDeviceSession;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
    Route::get('/forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'store'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:5,1')->name('password.update');
});

Route::post('/locale', [LocaleController::class, 'update'])
    ->middleware('throttle:30,1')
    ->name('locale.update');

Route::middleware(['auth', EnsureUserDeviceSession::class, EnsurePasswordChanged::class])->group(function (): void {
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::get('/account', [AccountController::class, 'edit'])->name('account.edit');
    Route::patch('/account', [AccountController::class, 'update'])->name('account.update');
    Route::patch('/account/subtitle-preference', [AccountController::class, 'updateSubtitlePreference'])
        ->middleware('throttle:30,1')
        ->name('account.subtitle-preference.update');
    Route::delete('/account/devices/{device}', [AccountController::class, 'destroyDevice'])
        ->name('account.devices.destroy');
    Route::get('/', [MovieController::class, 'index'])->name('home');
    Route::get('/seasons/{season}', [CatalogController::class, 'season'])
        ->where('season', '([1-9]|10)')
        ->name('seasons.show');
    Route::get('/friends-library', [CatalogController::class, 'index'])->name('friends-library.index');
    Route::get('/favorites', [FavoriteController::class, 'index'])->name('favorites.index');
    Route::put('/movies/{movie}/favorite', [FavoriteController::class, 'storeMovie'])->name('movies.favorites.store');
    Route::delete('/movies/{movie}/favorite', [FavoriteController::class, 'destroyMovie'])->name('movies.favorites.destroy');
    Route::put('/series/{series}/favorite', [FavoriteController::class, 'storeSeries'])->name('series.favorites.store');
    Route::delete('/series/{series}/favorite', [FavoriteController::class, 'destroySeries'])->name('series.favorites.destroy');
    Route::get('/friends-library/source-search', [MovieImportController::class, 'search'])
        ->middleware(['can:add-movies', 'throttle:movie-source-search'])
        ->name('friends-library.source-search');
    Route::get('/watch-history', [WatchHistoryController::class, 'index'])->name('watch-history.index');
    Route::redirect('/movies', '/');
    Route::get('/movies/{movie}', [MovieController::class, 'show'])->name('movies.show');
    Route::get('/movies/{movie}/poster', [MovieController::class, 'poster'])->name('movies.poster');
    Route::get('/movies/{movie}/stream', [MovieController::class, 'stream'])->name('movies.stream');
    Route::get('/movies/{movie}/download', [MovieController::class, 'download'])->name('movies.download');
    Route::get('/movies/{movie}/subtitles', [MovieController::class, 'subtitle'])->name('movies.subtitle');
    Route::get('/movies/{movie}/subtitles/search', [SubtitleSearchController::class, 'searchMovie'])
        ->middleware('throttle:10,1')
        ->name('movies.subtitle-search');
    Route::post('/movies/{movie}/subtitles/select', [SubtitleSearchController::class, 'selectMovie'])
        ->middleware('throttle:10,1')
        ->name('movies.subtitle-select');
    Route::get('/movies/{movie}/subtitles/embedded/{streamIndex}', [EmbeddedSubtitleController::class, 'showMovie'])
        ->whereNumber('streamIndex')
        ->name('movies.embedded-subtitles.show');
    Route::get('/movies/{movie}/subtitles/tracks/{subtitleTrack}', [SubtitleTrackController::class, 'showMovie'])
        ->name('movies.subtitle-tracks.show');
    Route::post('/movies/{movie}/progress', [MovieProgressController::class, 'store'])->name('movies.progress');
    Route::get('/series/{series}', [SeriesController::class, 'show'])->name('series.show');
    Route::get('/series/{series}/poster', [SeriesController::class, 'poster'])->name('series.poster');
    Route::get('/series/{series}/seasons/{season}', [SeriesController::class, 'season'])
        ->where('season', '[1-9][0-9]?')
        ->name('series.seasons.show');
    Route::middleware('can:manage-users')->prefix('manage/users')->name('admin.users.')->group(function (): void {
        Route::get('/', [UserManagementController::class, 'index'])->name('index');
        Route::post('/', [UserManagementController::class, 'store'])->name('store');
        Route::post('/{user}/invite', [UserManagementController::class, 'invite'])
            ->middleware('throttle:5,1')
            ->name('invite');
        Route::patch('/{user}', [UserManagementController::class, 'update'])->name('update');
        Route::delete('/{user}', [UserManagementController::class, 'destroy'])->name('destroy');
    });
    Route::middleware('can:manage-users')->prefix('manage/reports')->name('admin.reports.')->group(function (): void {
        Route::get('/activity', [UserActivityReportController::class, 'index'])->name('activity.index');
        Route::get('/activity/export', [UserActivityReportController::class, 'export'])->name('activity.export');
    });
    Route::middleware('can:add-movies')->prefix('manage/library')->name('admin.library.')->group(function (): void {
        Route::get('/movies/create', [LibraryController::class, 'createMovie'])->name('movies.create');
        Route::get('/movies/source-search', [MovieImportController::class, 'search'])
            ->middleware('throttle:movie-source-search')
            ->name('movies.source-search');
        Route::post('/movies/source-select', [MovieImportController::class, 'select'])->middleware('throttle:movie-source-select')->name('movies.source-select');
        Route::post('/movies/import', [MovieImportController::class, 'store'])->middleware('throttle:movie-import-store')->name('movies.import');
        Route::get('/movies/imports/status', [MovieImportStatusController::class, 'index'])->middleware('throttle:movie-import-status')->name('movies.imports.status');
        Route::post('/movies/imports/{import}/start', [MovieImportStatusController::class, 'start'])->middleware('throttle:movie-import-start')->name('movies.imports.start');
        Route::delete('/movies/imports/{import}', [MovieImportStatusController::class, 'destroy'])->middleware('throttle:movie-import-destroy')->name('movies.imports.destroy');
    });
    Route::middleware('can:add-series')->prefix('manage/library')->name('admin.library.')->group(function (): void {
        Route::get('/series/create', [LibraryController::class, 'createSeries'])->name('series.create');
        Route::get('/series/import/search', [SeriesImportController::class, 'search'])
            ->middleware('throttle:movie-source-search')
            ->name('series.import.search');
        Route::post('/series/import/preview', [SeriesImportController::class, 'preview'])
            ->middleware('throttle:movie-source-select')
            ->name('series.import.preview');
        Route::post('/series/imports', [SeriesImportController::class, 'store'])
            ->middleware('throttle:movie-import-store')
            ->name('series.imports.store');
        Route::get('/series/imports/status', [SeriesImportController::class, 'index'])
            ->middleware('throttle:movie-import-status')
            ->name('series.imports.status');
        Route::post('/series/imports/{seriesImport}/retry', [SeriesImportController::class, 'retry'])
            ->middleware('throttle:movie-import-start')
            ->name('series.imports.retry');
        Route::post('/series/imports/{seriesImport}/retry-subtitles', [SeriesImportController::class, 'retrySubtitles'])
            ->middleware('throttle:movie-import-start')
            ->name('series.imports.retry-subtitles');
        Route::post('/series/imports/{seriesImport}/mark-subtitles-reviewed', [SeriesImportController::class, 'markSubtitlesReviewed'])
            ->middleware('throttle:movie-import-start')
            ->name('series.imports.mark-subtitles-reviewed');
        Route::delete('/series/imports/{seriesImport}', [SeriesImportController::class, 'destroy'])
            ->middleware('throttle:movie-import-destroy')
            ->name('series.imports.destroy');
    });
    Route::middleware('can:manage-users')->prefix('manage/library')->name('admin.library.')->group(function (): void {
        Route::get('/', [LibraryController::class, 'index'])->name('index');
        Route::post('/series/imports/{seriesImport}/refresh-poster', [SeriesImportController::class, 'refreshPoster'])
            ->middleware('throttle:10,1')
            ->name('series.imports.refresh-poster');
        Route::post('/movies', [MovieUploadController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('movies.store');
        Route::get('/movies/{movie}', [MovieAdminController::class, 'show'])->name('movies.show');
        Route::get('/movies/{movie}/edit', [MovieAdminController::class, 'edit'])->name('movies.edit');
        Route::post('/movies/{movie}/refresh-metadata', [MovieAdminController::class, 'refreshMetadata'])
            ->middleware('throttle:10,1')
            ->name('movies.refresh-metadata');
        Route::post('/movies/{movie}/retry-subtitles', [MovieAdminController::class, 'retrySubtitles'])
            ->middleware('throttle:10,1')
            ->name('movies.retry-subtitles');
        Route::patch('/movies/{movie}', [MovieAdminController::class, 'update'])->name('movies.update');
        Route::delete('/movies/{movie}', [MovieAdminController::class, 'destroy'])->name('movies.destroy');
        Route::post('/movies/{movie}/prepare', [MoviePreparationController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('movies.prepare');
        Route::get('/series/{series}/edit', [SeriesAdminController::class, 'edit'])->name('series.edit');
        Route::patch('/series/{series}', [SeriesAdminController::class, 'update'])->name('series.update');
        Route::delete('/series/{series}', [SeriesAdminController::class, 'destroy'])->name('series.destroy');
        Route::post('/movies/uploads', [MovieUploadSessionController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('movies.uploads.store');
        Route::get('/movies/uploads/{uploadId}', [MovieUploadSessionController::class, 'show'])
            ->whereUuid('uploadId')
            ->middleware('throttle:120,1')
            ->name('movies.uploads.show');
        Route::post('/movies/uploads/{uploadId}', [MovieUploadSessionController::class, 'update'])
            ->whereUuid('uploadId')
            ->middleware('throttle:2400,1')
            ->name('movies.uploads.update');
        Route::post('/movies/uploads/{uploadId}/complete', [MovieUploadSessionController::class, 'complete'])
            ->whereUuid('uploadId')
            ->middleware('throttle:20,1')
            ->name('movies.uploads.complete');
        Route::delete('/movies/uploads/{uploadId}', [MovieUploadSessionController::class, 'destroy'])
            ->whereUuid('uploadId')
            ->middleware('throttle:30,1')
            ->name('movies.uploads.destroy');
        Route::post('/series/episodes/uploads', [SeriesEpisodeUploadSessionController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('series.uploads.store');
        Route::get('/series/episodes/uploads/{uploadId}', [SeriesEpisodeUploadSessionController::class, 'show'])
            ->whereUuid('uploadId')
            ->middleware('throttle:120,1')
            ->name('series.uploads.show');
        Route::post('/series/episodes/uploads/{uploadId}', [SeriesEpisodeUploadSessionController::class, 'update'])
            ->whereUuid('uploadId')
            ->middleware('throttle:2400,1')
            ->name('series.uploads.update');
        Route::post('/series/episodes/uploads/{uploadId}/complete', [SeriesEpisodeUploadSessionController::class, 'complete'])
            ->whereUuid('uploadId')
            ->middleware('throttle:20,1')
            ->name('series.uploads.complete');
        Route::delete('/series/episodes/uploads/{uploadId}', [SeriesEpisodeUploadSessionController::class, 'destroy'])
            ->whereUuid('uploadId')
            ->middleware('throttle:30,1')
            ->name('series.uploads.destroy');
        Route::post('/series', [SeriesUploadController::class, 'store'])->name('series.store');
        Route::post('/episodes', [SeriesUploadController::class, 'storeEpisode'])
            ->middleware('throttle:60,1')
            ->name('episodes.store');
    });
    Route::get('/episodes/{episode}', [PlayerController::class, 'show'])->name('episodes.show');
    Route::get('/episodes/{episode}/poster', [PlayerController::class, 'poster'])->name('episodes.poster');
    Route::get('/episodes/{episode}/stream', [PlayerController::class, 'stream'])->name('episodes.stream');
    Route::get('/episodes/{episode}/download', [PlayerController::class, 'download'])->name('episodes.download');
    Route::get('/episodes/{episode}/subtitles', [PlayerController::class, 'subtitle'])->name('episodes.subtitle');
    Route::get('/episodes/{episode}/subtitles/search', [SubtitleSearchController::class, 'searchEpisode'])
        ->middleware('throttle:10,1')
        ->name('episodes.subtitle-search');
    Route::post('/episodes/{episode}/subtitles/select', [SubtitleSearchController::class, 'selectEpisode'])
        ->middleware('throttle:10,1')
        ->name('episodes.subtitle-select');
    Route::get('/episodes/{episode}/subtitles/embedded/{streamIndex}', [EmbeddedSubtitleController::class, 'showEpisode'])
        ->whereNumber('streamIndex')
        ->name('episodes.embedded-subtitles.show');
    Route::get('/episodes/{episode}/subtitles/tracks/{subtitleTrack}', [SubtitleTrackController::class, 'showEpisode'])
        ->name('episodes.subtitle-tracks.show');
    Route::post('/episodes/{episode}/progress', [WatchProgressController::class, 'store'])->name('episodes.progress');
});
