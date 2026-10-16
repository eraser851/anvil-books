<?php

use App\Http\Controllers\AppearanceController;
use App\Http\Controllers\DesignController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\NotFoundController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function () {
    return view('welcome');
});

// First-run setup. Until setup has finished, every other page sends people here;
// once it has finished, these pages send people to the sign-in page (see InstallGuard).
// A step opens only when the steps before it are done (see EnsureInstallStep).
Route::prefix('install')->name('install.')->controller(InstallController::class)->group(function (): void {
    Route::get('/', 'welcome')->name('welcome');

    Route::middleware('install.step:database')->group(function (): void {
        Route::get('/database', 'database')->name('database');
        Route::post('/database', 'storeDatabase')->name('database.store');
        Route::post('/database/test', 'testDatabase')->name('database.test');
    });

    Route::middleware('install.step:owner')->group(function (): void {
        Route::get('/owner', 'owner')->name('owner');
        Route::post('/owner', 'storeOwner')->name('owner.store');
    });

    Route::middleware('install.step:business')->group(function (): void {
        Route::get('/business', 'business')->name('business');
        Route::post('/business', 'storeBusiness')->name('business.store');
    });

    Route::middleware('install.step:chart')->group(function (): void {
        Route::get('/chart', 'chart')->name('chart');
        Route::post('/chart', 'storeChart')->name('chart.store');
    });

    Route::middleware('install.step:done')->group(function (): void {
        Route::get('/done', 'review')->name('done');
        Route::post('/done', 'finish')->name('finish');
    });
});

// Signing in is not built yet. This page says so honestly, and gives
// the framework a "login" route to send people to.
Route::view('/login', 'auth.login')->name('login');

// Addresses that match nothing still pass through the web middleware, so
// before setup finishes they go to /install instead of showing a 404. This is
// Route::fallback() for every request method, so a form posted to an address
// that does not exist still gets a 404 and not a 405.
Route::any('{fallbackPlaceholder}', NotFoundController::class)->where('fallbackPlaceholder', '.*')->fallback();

// The design page lists every component. It is off in production unless asked for.
if (config('anvil.design_page')) {
    Route::get('/design', DesignController::class)->name('design');
}

Route::get('/settings/appearance', [AppearanceController::class, 'edit'])->name('appearance.edit');
Route::post('/settings/appearance', [AppearanceController::class, 'update'])->name('appearance.update');
Route::get('/settings/appearance/preview', [AppearanceController::class, 'preview'])->name('appearance.preview');

// A stylesheet: no session, so fetching it writes nothing and sets no cookie.
Route::get('/appearance/custom.css', [AppearanceController::class, 'stylesheet'])
    ->name('appearance.custom')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);
