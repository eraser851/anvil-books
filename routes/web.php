<?php

use App\Http\Controllers\BooksSettingsController;
use App\Http\Controllers\DesignController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Install\ChartController;
use App\Http\Controllers\Install\CurrencyController;
use App\Http\Controllers\Install\FiscalYearController;
use Illuminate\Support\Facades\Route;

// Books' own setup steps, in the shared wizard (see docs/shared-platform.md, "The setup
// steps"): the currency, the fiscal year's first month, and how to start the chart of
// accounts. The rest of /install is the platform's.
Route::prefix('install')->name('install.')->middleware('throttle:install')->group(function (): void {
    Route::middleware('install.step:currency')->group(function (): void {
        Route::get('/currency', [CurrencyController::class, 'show'])->name('currency');
        Route::post('/currency', [CurrencyController::class, 'store'])->name('currency.store');
    });

    Route::middleware('install.step:fiscal-year')->group(function (): void {
        Route::get('/fiscal-year', [FiscalYearController::class, 'show'])->name('fiscal-year');
        Route::post('/fiscal-year', [FiscalYearController::class, 'store'])->name('fiscal-year.store');
    });

    Route::middleware('install.step:chart')->group(function (): void {
        Route::get('/chart', [ChartController::class, 'show'])->name('chart');
        Route::post('/chart', [ChartController::class, 'store'])->name('chart.store');
    });
});

// Books' own pages need a signed-in person. Setup, signing in, the health check and the
// Settings pages are the shared platform's (packages/platform/routes/web.php and
// packages/ui/routes/web.php).
Route::middleware('auth')->group(function (): void {
    Route::get('/', HomeController::class)->name('home');

    // The books' part of Settings > General (the currency, shown only, and the fiscal
    // year's first month, which changes until the first entry posts): for the owner only,
    // like the rest of the page.
    Route::post('/settings/general/books', [BooksSettingsController::class, 'update'])
        ->name('general.books.update')
        ->middleware('can:manage-general');

    // The design page lists every component. It is off in production unless asked for.
    if (config('anvil.design_page')) {
        Route::get('/design', DesignController::class)->name('design');
    }
});
