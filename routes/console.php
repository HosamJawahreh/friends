<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('friends:retry-missing-subtitles')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping(180);

Schedule::command('friends:retry-library-completion-emails')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping(180);
