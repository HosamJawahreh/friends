<?php

use App\Http\Controllers\Admin\EpisodeUploadController;
use App\Http\Controllers\Admin\MovieUploadController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\MovieController;
use App\Http\Controllers\MovieProgressController;
use App\Http\Controllers\PlayerController;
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
    Route::middleware('can:manage-users')->prefix('manage/users')->name('admin.users.')->group(function (): void {
        Route::get('/', [UserManagementController::class, 'index'])->name('index');
        Route::post('/', [UserManagementController::class, 'store'])->name('store');
        Route::patch('/{user}', [UserManagementController::class, 'update'])->name('update');
        Route::delete('/{user}', [UserManagementController::class, 'destroy'])->name('destroy');
    });
    Route::middleware('can:manage-users')->prefix('manage/movies')->name('admin.movies.')->group(function (): void {
        Route::get('/', [MovieUploadController::class, 'index'])->name('index');
        Route::post('/', [MovieUploadController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('store');
    });
    Route::middleware('can:manage-users')->prefix('manage/uploads')->name('admin.episodes.uploads.')->group(function (): void {
        Route::get('/', [EpisodeUploadController::class, 'index'])->name('index');
        Route::get('/{season}', [EpisodeUploadController::class, 'season'])
            ->where('season', '([1-9]|10)')
            ->name('season');
        Route::post('/', [EpisodeUploadController::class, 'store'])
            ->middleware('throttle:60,1')
            ->name('store');
    });
    Route::get('/episodes/{episode}', [PlayerController::class, 'show'])->name('episodes.show');
    Route::get('/episodes/{episode}/poster', [PlayerController::class, 'poster'])->name('episodes.poster');
    Route::get('/episodes/{episode}/stream', [PlayerController::class, 'stream'])->name('episodes.stream');
    Route::get('/episodes/{episode}/subtitles', [PlayerController::class, 'subtitle'])->name('episodes.subtitle');
    Route::post('/episodes/{episode}/progress', [WatchProgressController::class, 'store'])->name('episodes.progress');
});
