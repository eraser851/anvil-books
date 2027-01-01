<?php

use Anvil\Platform\Http\Controllers\AboutController;
use Anvil\Platform\Http\Controllers\Auth\LockController;
use Anvil\Platform\Http\Controllers\Auth\PasswordController;
use Anvil\Platform\Http\Controllers\Auth\PasswordResetController;
use Anvil\Platform\Http\Controllers\Auth\SignInController;
use Anvil\Platform\Http\Controllers\BackupsController;
use Anvil\Platform\Http\Controllers\BrandingController;
use Anvil\Platform\Http\Controllers\ExportController;
use Anvil\Platform\Http\Controllers\GeneralController;
use Anvil\Platform\Http\Controllers\HealthController;
use Anvil\Platform\Http\Controllers\IconsController;
use Anvil\Platform\Http\Controllers\InstallController;
use Anvil\Platform\Http\Controllers\InstallImportController;
use Anvil\Platform\Http\Controllers\InstallRestoreController;
use Anvil\Platform\Http\Controllers\NotFoundController;
use Anvil\Platform\Http\Controllers\SecurityController;
use Anvil\Platform\Http\Controllers\UpdatesController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// The health check at /up, outside the "web" group, so a poll starts no session and
// writes nothing. The framework's own health page loads files from other sites, which
// the Content Security Policy forbids, so it is not used.
Route::get('/up', HealthController::class)->name('health');

// The platform's pages, in the "web" group like an application's own routes
// (see Anvil\Platform\PlatformServiceProvider).
Route::middleware('web')->group(function (): void {
    // First-run setup. Until setup has finished, every other page sends people here;
    // once it has finished, these pages send people to the sign-in page (see InstallGuard).
    // The steps open only after the setup code has been entered, and each one only
    // when the steps before it are done (see EnsureInstallStep). Every address here is
    // rate-limited; the code and the connection test more tightly (see PlatformServiceProvider).
    // A product's own steps have their routes in the application, under the same
    // prefix, names and limits (see docs/shared-platform.md, "The setup steps").
    Route::prefix('install')->name('install.')->middleware('throttle:install')->controller(InstallController::class)->group(function (): void {
        Route::get('/', 'welcome')->name('welcome');

        // The setup code is only ever posted from the form. No address takes it: an address
        // stays in the browser's history. (The desktop app opens setup with a one-time file
        // instead; see Anvil\Platform\Install\SetupOpenFile.)
        Route::post('/unlock', 'unlock')->name('unlock')->middleware('throttle:install-code');

        Route::middleware('install.step:database')->group(function (): void {
            Route::get('/database', 'database')->name('database');
            Route::post('/database', 'storeDatabase')->name('database.store');
            Route::post('/database/test', 'testDatabase')->name('database.test')->middleware('throttle:install-connection-test');
        });

        Route::middleware('install.step:owner')->group(function (): void {
            Route::get('/owner', 'owner')->name('owner');
            Route::post('/owner', 'storeOwner')->name('owner.store');

            // Instead of making an owner: bring in an export from another install of the
            // same version. Open once the database is chosen, closed when setup is finished.
            Route::get('/import', [InstallImportController::class, 'show'])->name('import');
            Route::post('/import', [InstallImportController::class, 'store'])->name('import.store')->middleware('throttle:install-import');

            // Also instead of making an owner: restore an encrypted backup (the backup file, and the
            // key file or passphrase that opens it). Same gates as the import, and the same restore as
            // "php artisan anvil:backup:restore": the same version, an empty database, every check.
            Route::get('/restore', [InstallRestoreController::class, 'show'])->name('restore');
            Route::post('/restore', [InstallRestoreController::class, 'store'])->name('restore.store')->middleware('throttle:install-restore');
        });

        // The business or household (OrganizationStep).
        Route::middleware('install.step:business')->group(function (): void {
            Route::get('/business', 'business')->name('business');
            Route::post('/business', 'storeBusiness')->name('business.store');
        });

        Route::middleware('install.step:done')->group(function (): void {
            Route::get('/done', 'review')->name('done');
            Route::post('/done', 'finish')->name('finish');
        });
    });

    // Signing in and out. Wrong passwords are limited per account (see SignInRequest)
    // and every sign-in attempt per network address (see PlatformServiceProvider).
    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [SignInController::class, 'create'])->name('login');
        Route::post('/login', [SignInController::class, 'store'])->name('login.store')->middleware('throttle:sign-in');
    });

    // A forgotten password, on the desktop app only: the page its menu item leads to, with a one-time
    // pass from this computer (see Anvil\Platform\Password\ResetPass). On a server these addresses
    // answer 404; there it is reset with "php artisan anvil:password:reset". Nothing on the web
    // makes a pass. Open to someone signed in or locked too (see EndOldSessions, LockWhenIdle).
    Route::middleware('throttle:password-reset')->prefix('password/reset')->name('password.')->controller(PasswordResetController::class)->group(function (): void {
        Route::get('/', 'show')->name('reset');
        Route::post('/', 'store')->name('reset.store');
    });

    // Where the launcher's local page sends the pass. The pass proves the request, so there is no
    // forgery token; and no session, which the controller starts only for the right one.
    Route::post('/password/reset/open', [PasswordResetController::class, 'open'])->name('password.reset.open')->middleware('throttle:password-reset-open')
        ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);

    Route::post('/logout', [SignInController::class, 'destroy'])->name('logout')->middleware('auth');

    // The app lock (Settings > Security; see Anvil\Platform\Lock\AppLock): the lock page, the
    // password that unlocks it (wrong ones are counted per account, and five in 15 minutes sign
    // the person out; the form is also limited per minute), "Lock now", and the status the page
    // script asks for. LockWhenIdle lets these through and does not count them as use.
    Route::middleware('auth')->prefix('lock')->name('lock.')->controller(LockController::class)->group(function (): void {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'unlock')->name('unlock')->middleware('throttle:app-lock');
        Route::post('/now', 'lockNow')->name('now');
        Route::get('/status', 'status')->name('status');
    });

    Route::middleware('auth')->group(function (): void {
        // About: the version, the license and its text, where the source code is, and the
        // third-party notices, for everyone who is signed in. The page itself leaves the two
        // folders on the computer out for anyone but the owner.
        Route::get('/settings/about', [AboutController::class, 'show'])->name('about.show');
        Route::get('/settings/about/license', [AboutController::class, 'license'])->name('about.license');
        Route::get('/settings/about/notices', [AboutController::class, 'notices'])->name('about.notices');

        // General: the install's time zone, for the owner only, because it decides what
        // "today" is for everyone. Anyone else gets a 403.
        Route::middleware('can:manage-general')->group(function (): void {
            Route::get('/settings/general', [GeneralController::class, 'edit'])->name('general.edit');
            Route::post('/settings/general', [GeneralController::class, 'update'])->name('general.update');
        });

        // Security: everyone signed in changes their own password there. The app lock on the same
        // page is for the owner only, because it is one setting for everyone: the page leaves it
        // out for anyone else, and saving it answers 403. A wrong current password is counted with
        // the lock page's, so the form has the lock page's limit too.
        Route::get('/settings/security', [SecurityController::class, 'edit'])->name('security.edit');
        Route::post('/settings/security', [SecurityController::class, 'update'])->name('security.update')->middleware('can:manage-security');
        Route::post('/settings/security/password', [PasswordController::class, 'update'])->name('security.password.update')->middleware('throttle:app-lock');

        // Branding: the business name and address, the logo and the accent color, for the
        // owner only, because everyone sees them. Anyone else gets a 403. Each part has
        // its own form, so a mistake in one does not hold back another.
        Route::middleware('can:manage-branding')->group(function (): void {
            Route::get('/settings/branding', [BrandingController::class, 'edit'])->name('branding.edit');
            Route::post('/settings/branding/business', [BrandingController::class, 'updateBusiness'])->name('branding.business.update');
            Route::post('/settings/branding/logo', [BrandingController::class, 'storeLogo'])->name('branding.logo.update');
            Route::delete('/settings/branding/logo', [BrandingController::class, 'destroyLogo'])->name('branding.logo.destroy');
            Route::post('/settings/branding/accent', [BrandingController::class, 'updateAccent'])->name('branding.accent.update');
        });

        // Export: everything in this install as one ZIP file, for the owner only: it holds
        // every account's password hash. The download is limited to a few a minute.
        Route::middleware('can:manage-export')->group(function (): void {
            Route::get('/settings/export', [ExportController::class, 'show'])->name('export.show');
            Route::post('/settings/export', [ExportController::class, 'download'])->name('export.download')->middleware('throttle:export');
        });

        // Backups: encrypted, kept in the backups folder, for the owner only. Anyone
        // else gets a 403. The rate limits are for each signed-in person, so someone
        // who may not use the page cannot use up the owner's.
        Route::middleware('can:manage-backups')->group(function (): void {
            Route::get('/settings/backups', [BackupsController::class, 'show'])->name('backups.show');
            Route::post('/settings/backups', [BackupsController::class, 'run'])->name('backups.run')->middleware('throttle:backup-now');
            Route::post('/settings/backups/key', [BackupsController::class, 'createKey'])->name('backups.key.create')->middleware('throttle:backup-now');
            Route::post('/settings/backups/key/copy', [BackupsController::class, 'copyKey'])->name('backups.key.copy')->middleware('throttle:backup-key-copy');
            Route::post('/settings/backups/key/saved', [BackupsController::class, 'keySaved'])->name('backups.key.saved')->middleware('throttle:backup-key-saved');
            Route::post('/settings/backups/download', [BackupsController::class, 'download'])->name('backups.download')->middleware('throttle:backup-download');
        });

        // Updates: installing a newer version from a package the owner downloaded, for the owner
        // only. Preparing reads and unpacks a whole package, and installing restarts the app, so
        // both are limited to a few a minute for each signed-in person.
        Route::middleware('can:manage-updates')->group(function (): void {
            Route::get('/settings/updates', [UpdatesController::class, 'show'])->name('updates.show');
            Route::post('/settings/updates', [UpdatesController::class, 'prepare'])->name('updates.prepare')->middleware('throttle:update');
            Route::post('/settings/updates/install', [UpdatesController::class, 'install'])->name('updates.install')->middleware('throttle:update');
            Route::post('/settings/updates/discard', [UpdatesController::class, 'discard'])->name('updates.discard')->middleware('throttle:update');
        });
    });

    // The product's icons and web manifest (from product.json): no session and no sign-in,
    // because the browser asks for them on every page, the setup and sign-in pages too.
    // Before setup they are open (see InstallGuard), and during maintenance (see Wiring).
    Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])->group(function (): void {
        Route::get('/favicon.ico', [IconsController::class, 'favicon'])->name('icons.favicon');
        Route::get('/manifest.webmanifest', [IconsController::class, 'manifest'])->name('icons.manifest');
        Route::get('/icons/{file}', [IconsController::class, 'show'])->name('icons.show')->where('file', '[A-Za-z0-9._-]+');
    });

    // The uploaded logo, as an image: no session, so fetching it writes nothing and
    // sets no cookie. It needs no sign-in, because the sign-in page shows it. Before
    // setup has finished it is not reachable: like every page, it goes to /install.
    Route::get('/branding/logo', [BrandingController::class, 'logo'])
        ->name('branding.logo')
        ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);

    // Addresses that match nothing still pass through the web middleware, so
    // before setup finishes they go to /install instead of showing a 404. This is
    // Route::fallback() for every request method, so a form posted to an address
    // that does not exist still gets a 404 and not a 405.
    Route::any('{fallbackPlaceholder}', NotFoundController::class)->where('fallbackPlaceholder', '.*')->fallback();
});
