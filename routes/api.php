<?php

use App\Http\Controllers\Api\OracleMovieImportController;
use App\Http\Middleware\AuthenticateOracleMovieResolver;
use Illuminate\Support\Facades\Route;

Route::post('/internal/oracle/v1/movie-imports', OracleMovieImportController::class)
    ->middleware([AuthenticateOracleMovieResolver::class, 'throttle:30,1'])
    ->name('api.internal.oracle.movie-imports.store');
