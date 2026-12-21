<?php

use App\Http\Controllers\Admin\LibraryController;
use App\Http\Controllers\Admin\MovieAdminController;
use App\Http\Controllers\Admin\MovieDiagnosticController;
use App\Http\Controllers\Admin\MoviePreparationController;
use App\Http\Controllers\Admin\MovieUploadController;
use App\Http\Controllers\Admin\MovieUploadSessionController;
use App\Http\Controllers\Admin\SeriesUploadController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\MovieController;
use App\Http\Controllers\MovieProgressController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\SeriesController;
use App\Http\Controllers\WatchProgressController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::get('/', [CatalogController::class, 'index'])->name('home');
    Route::get('/seasons/{season}', [CatalogController::class, 'season'])
        ->where('season', '([1-9]|10)')
        ->name('seasons.show');
    Route::get('/movies', [MovieController::class, 'index'])->name('movies.index');
    Route::get('/movies/{movie}', [MovieController::class, 'show'])->name('movies.show');
    Route::get('/movies/{movie}/poster', [MovieController::class, 'poster'])->name('movies.poster');
    Route::get('/movies/{movie}/stream', [MovieController::class, 'stream'])->name('movies.stream');
    Route::post('/movies/{movie}/progress', [MovieProgressController::class, 'store'])->name('movies.progress');
    Route::get('/series/{series}', [SeriesController::class, 'show'])->name('series.show');
    Route::get('/series/{series}/poster', [SeriesController::class, 'poster'])->name('series.poster');
    Route::get('/series/{series}/seasons/{season}', [SeriesController::class, 'season'])
        ->where('season', '[1-9][0-9]?')
        ->name('series.seasons.show');
    Route::middleware('can:manage-users')->prefix('manage/users')->name('admin.users.')->group(function (): void {
        Route::get('/', [UserManagementController::class, 'index'])->name('index');
        Route::post('/', [UserManagementController::class, 'store'])->name('store');
        Route::patch('/{user}', [UserManagementController::class, 'update'])->name('update');
        Route::delete('/{user}', [UserManagementController::class, 'destroy'])->name('destroy');
    });
    Route::middleware('can:manage-users')->prefix('manage/library')->name('admin.library.')->group(function (): void {
        Route::get('/', [LibraryController::class, 'index'])->name('index');
        Route::post('/movies', [MovieUploadController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('movies.store');
        Route::get('/movies/{movie}', [MovieAdminController::class, 'show'])->name('movies.show');
        Route::get('/movies/{movie}/edit', [MovieAdminController::class, 'edit'])->name('movies.edit');
        Route::patch('/movies/{movie}', [MovieAdminController::class, 'update'])->name('movies.update');
        Route::delete('/movies/{movie}', [MovieAdminController::class, 'destroy'])->name('movies.destroy');
        Route::post('/movies/{movie}/poster/generate', [MovieAdminController::class, 'generatePoster'])
            ->middleware('throttle:10,1')
            ->name('movies.poster.generate');
        Route::post('/movies/{movie}/prepare', [MoviePreparationController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('movies.prepare');
        Route::get('/movies/{movie}/diagnostic', [MovieDiagnosticController::class, 'show'])
            ->middleware('throttle:30,1')
            ->name('movies.diagnostic');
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
        Route::post('/series', [SeriesUploadController::class, 'store'])->name('series.store');
        Route::post('/episodes', [SeriesUploadController::class, 'storeEpisode'])
            ->middleware('throttle:60,1')
            ->name('episodes.store');
    });
    Route::get('/episodes/{episode}', [PlayerController::class, 'show'])->name('episodes.show');
    Route::get('/episodes/{episode}/poster', [PlayerController::class, 'poster'])->name('episodes.poster');
    Route::get('/episodes/{episode}/stream', [PlayerController::class, 'stream'])->name('episodes.stream');
    Route::get('/episodes/{episode}/subtitles', [PlayerController::class, 'subtitle'])->name('episodes.subtitle');
    Route::post('/episodes/{episode}/progress', [WatchProgressController::class, 'store'])->name('episodes.progress');
});
