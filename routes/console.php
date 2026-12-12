<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('liturgical:warm-cache')
    ->dailyAt('03:00')
    ->withoutOverlapping();

Schedule::command('cantores:prune-device-pairings')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('cantores:prune-quote-images')
    ->dailyAt('03:30')
    ->withoutOverlapping();
