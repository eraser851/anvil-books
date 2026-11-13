<?php

use Anvil\Ui\Http\Controllers\AppearanceController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// The design system's pages, in the "web" group like an application's own routes
// (see Anvil\Ui\UiServiceProvider).
Route::middleware('web')->group(function (): void {
    // Settings > Appearance: the theme, light or dark mode, the fonts and the Custom theme,
    // and (for the owner) the look for everyone.
    Route::middleware('auth')->group(function (): void {
        Route::get('/settings/appearance', [AppearanceController::class, 'edit'])->name('appearance.edit');
        Route::post('/settings/appearance', [AppearanceController::class, 'update'])->name('appearance.update');
        Route::get('/settings/appearance/preview', [AppearanceController::class, 'preview'])->name('appearance.preview');
        // It clears the person's own choices, so it is a form with the usual token, never an address to open.
        Route::post('/settings/appearance/use-everyone', [AppearanceController::class, 'useEveryone'])->name('appearance.use-everyone');
        Route::post('/settings/appearance/everyone', [AppearanceController::class, 'updateEveryone'])->name('appearance.everyone.update');
    });

    // Stylesheets and the Omarchy check: no session, so fetching them writes nothing and
    // sets no cookie. The first only repeats the colors saved in the visitor's own cookie;
    // the others hold the install's own look (the sign-in and setup pages use them), so
    // none needs a sign-in. Before setup has finished they are open too (see InstallGuard).
    $noSession = [StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class];

    Route::get('/appearance/custom.css', [AppearanceController::class, 'stylesheet'])
        ->name('appearance.custom')
        ->withoutMiddleware($noSession);

    Route::get('/appearance/everyone.css', [AppearanceController::class, 'everyoneStylesheet'])
        ->name('appearance.everyone')
        ->withoutMiddleware($noSession);

    Route::get('/appearance/omarchy.css', [AppearanceController::class, 'omarchyStylesheet'])
        ->name('appearance.omarchy')
        ->withoutMiddleware($noSession);

    Route::get('/appearance/omarchy.json', [AppearanceController::class, 'omarchyStatus'])
        ->name('appearance.omarchy.status')
        ->withoutMiddleware($noSession);
});
