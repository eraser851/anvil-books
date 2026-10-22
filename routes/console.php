<?php

use App\Backup\BackupSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The daily backup. Something still has to run the scheduler: a cron line that
// runs "php artisan schedule:run" every minute, or the desktop app's own.
BackupSchedule::register(app(Schedule::class));
