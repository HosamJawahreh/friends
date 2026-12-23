<?php

use App\Http\Controllers\Api\OracleMovieImportController;
use App\Http\Controllers\Api\OracleMovieTaskController;
use App\Http\Middleware\AuthenticateOracleMovieResolver;
use App\Http\Middleware\AuthenticateOracleWorker;
use Illuminate\Support\Facades\Route;

Route::post('/internal/oracle/v1/movie-imports', OracleMovieImportController::class)
    ->middleware([AuthenticateOracleMovieResolver::class, 'throttle:30,1'])
    ->name('api.internal.oracle.movie-imports.store');

Route::prefix('/internal/oracle/v1/tasks')->middleware([AuthenticateOracleWorker::class, 'throttle:600,1'])
    ->name('api.internal.oracle.tasks.')->group(function (): void {
        Route::post('/claim', [OracleMovieTaskController::class, 'claim'])->name('claim');
        Route::post('/heartbeat', [OracleMovieTaskController::class, 'heartbeat'])->name('heartbeat');
        Route::post('/{taskId}/complete', [OracleMovieTaskController::class, 'complete'])
            ->whereUuid('taskId')->name('complete');
        Route::post('/{taskId}/fail', [OracleMovieTaskController::class, 'fail'])
            ->whereUuid('taskId')->name('fail');
    });
