<?php

use App\Banking\WaitingFiles;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The daily backup and its catch-up are the platform's (see Anvil\Platform\PlatformServiceProvider).

// A bank file no one finished importing goes after a day (see App\Banking\WaitingFiles, which also sweeps when the next one is given).
Schedule::call(static fn () => app(WaitingFiles::class)->sweep())->hourly()->description('Delete bank files that have waited a day to be imported');
