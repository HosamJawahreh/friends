<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('queue:work movie_imports --queue=movie-imports --stop-when-empty --timeout=7200')
    ->everyMinute()
    ->withoutOverlapping(130)
    ->runInBackground();
