<?php

use App\Jobs\SyncEeaDatasetJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new SyncEeaDatasetJob('e1a'))
    ->name('sync-eea-e1a')
    ->dailyAt('03:00')
    ->withoutOverlapping();

Schedule::job(new SyncEeaDatasetJob('e2a'))
    ->name('sync-eea-e2a')
    ->hourly()
    ->withoutOverlapping();
