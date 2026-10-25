<?php

use Anvil\Ui\Http\Controllers\AppearanceController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// The design system's pages, in the "web" group like an application's own routes
// (see Anvil\Ui\UiServiceProvider).
Route::middleware('web')->group(function (): void {
    // Settings > Appearance: the theme, light or dark mode, the fonts and the Custom theme.
    Route::middleware('auth')->group(function (): void {
        Route::get('/settings/appearance', [AppearanceController::class, 'edit'])->name('appearance.edit');
        Route::post('/settings/appearance', [AppearanceController::class, 'update'])->name('appearance.update');
        Route::get('/settings/appearance/preview', [AppearanceController::class, 'preview'])->name('appearance.preview');
    });

    // A stylesheet: no session, so fetching it writes nothing and sets no cookie. It
    // only repeats the colors saved in the visitor's own cookie, so it needs no sign-in.
    Route::get('/appearance/custom.css', [AppearanceController::class, 'stylesheet'])
        ->name('appearance.custom')
        ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);
});
