<?php

use App\Http\Controllers\DesignController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Install\ChartController;
use Illuminate\Support\Facades\Route;

// Books' own setup step, in the shared wizard (see docs/shared-platform.md, "The setup
// steps"): how to start the chart of accounts. The rest of /install is the platform's.
Route::prefix('install')->name('install.')->middleware(['throttle:install', 'install.step:chart'])->group(function (): void {
    Route::get('/chart', [ChartController::class, 'show'])->name('chart');
    Route::post('/chart', [ChartController::class, 'store'])->name('chart.store');
});

// Books' own pages need a signed-in person. Setup, signing in, the health check and the
// Settings pages are the shared platform's (packages/platform/routes/web.php and
// packages/ui/routes/web.php).
Route::middleware('auth')->group(function (): void {
    Route::get('/', HomeController::class)->name('home');

    // The design page lists every component. It is off in production unless asked for.
    if (config('anvil.design_page')) {
        Route::get('/design', DesignController::class)->name('design');
    }
});
