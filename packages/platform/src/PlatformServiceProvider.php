<?php

namespace Anvil\Platform;

use Anvil\Core\Clock;
use Anvil\Core\Product;
use Anvil\Core\RecordSchemaFingerprint;
use Anvil\Platform\Backup\BackupLine;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\Backup\BackupSchedule;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Console\Commands\ApplyGuardsCommand;
use Anvil\Platform\Console\Commands\BackupCatchUpCommand;
use Anvil\Platform\Console\Commands\BackupCommand;
use Anvil\Platform\Console\Commands\BackupKeyCommand;
use Anvil\Platform\Console\Commands\BackupPruneCommand;
use Anvil\Platform\Console\Commands\BackupRestoreCommand;
use Anvil\Platform\Console\Commands\BackupVerifyCommand;
use Anvil\Platform\Console\Commands\ExportCommand;
use Anvil\Platform\Console\Commands\ImportCommand;
use Anvil\Platform\Console\Commands\PasswordResetCommand;
use Anvil\Platform\Console\Commands\SchedulerCommand;
use Anvil\Platform\Console\Commands\SchemaFingerprintCommand;
use Anvil\Platform\Console\Commands\SetupCodeCommand;
use Anvil\Platform\Console\Commands\UpdateBackupCommand;
use Anvil\Platform\Console\Commands\UpdateCommand;
use Anvil\Platform\Console\Commands\UpdateDiscardCommand;
use Anvil\Platform\Console\Commands\UpdateFinishCommand;
use Anvil\Platform\Console\Commands\UpdateStatusCommand;
use Anvil\Platform\Http\Middleware\EnsureInstallStep;
use Anvil\Platform\Lock\AppLock;
use Anvil\Platform\Password\ResetPass;
use Anvil\Platform\Password\ResetPassPage;
use Anvil\Platform\Support\BrandLogo;
use Anvil\Platform\Support\LiveConfiguration;
use Anvil\Platform\Support\Owner;
use Anvil\Platform\Support\ProductIcons;
use Anvil\Platform\Support\TrustedProxies;
use Anvil\Platform\Support\WriteLockSqliteConnection;
use Anvil\Platform\Update\UpdateTarget;
use Anvil\Ui\InstallAccent;
use Anvil\Ui\InstallAppearance;
use Anvil\Ui\Palettes;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * The shared platform, for an application on it (see docs/shared-platform.md).
 * An application lists this provider in bootstrap/providers.php, after
 * Anvil\Ui\UiServiceProvider, and hands its middleware and exception handling
 * to Anvil\Platform\Wiring in bootstrap/app.php. It brings:
 *
 *  - the defaults in config/anvil.php of this package (the data folder,
 *    backups, updates, payments, the logo and the setup steps);
 *  - the settings that come from the data folder (see LiveConfiguration), and the
 *    install's time zone for the shared clock (Anvil\Core\Clock);
 *  - the SQLite connection, which takes the write lock when a transaction begins
 *    (see WriteLockSqliteConnection);
 *  - the views, as anvil-platform::...;
 *  - the pages in routes/web.php of this package, with their rate limits;
 *  - the commands, and the daily backup and its catch-up in Laravel's scheduler;
 *  - who may use the General, Security, Branding, Export, Backups and Updates pages (the owner; see Owner);
 *  - the app lock's page data for the layout ("Lock now", the page script's data, the notice
 *    after unlocking; see Anvil\Platform\Lock\AppLock);
 *  - the health check at /up;
 *  - the install's accent color for the design system (Settings > Branding),
 *    and the look for everyone (appearance.json, Settings > Appearance);
 *  - the product's icons on every page, its web manifest, and the brand, the
 *    sign-in panel's line, the sidebar's backup line and the printed page's top
 *    line for the layouts;
 *  - the schema fingerprint recorded after every migration run.
 */
class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/anvil.php', 'anvil');

        // The Custom theme starts from the accent saved in Settings > Branding.
        $this->app->bind(InstallAccent::class, Branding::class);

        // The look for everyone, set by the owner in Settings > Appearance.
        $this->app->bind(InstallAppearance::class, AppearanceFile::class);

        // The setup wizard tests a database connection through this interface,
        // so tests can swap in a fake.
        $this->app->bind(ConnectionTester::class, fn (): ConnectionTester => new PdoConnectionTester);

        // Every SQLite connection is the platform's own, whose transactions take the write lock
        // when they begin on PHP 8.3 too: registered before anything connects.
        Connection::resolverFor('sqlite', static fn (...$arguments): WriteLockSqliteConnection => new WriteLockSqliteConnection(...$arguments));

        // The application key, the database setup chose, and where rate limits
        // are counted before setup: read from the data folder, before anything
        // connects or encrypts.
        LiveConfiguration::apply($this->app);

        // The shared clock reads the install's time zone from settings.json in the data
        // folder, each time it is asked, so a change in Settings > General is seen at once.
        Clock::zoneFrom(static fn (): ?string => (new SettingsStore)->timezone());

        // The reverse proxies that are believed about where a request came from (ANVIL_TRUSTED_PROXIES).
        TrustedProxies::apply();

        // The kind of computer this is, for the updater (a test binds another one).
        $this->app->singleton(UpdateTarget::class, fn (): UpdateTarget => UpdateTarget::current());
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'anvil-platform');

        // The setup steps' guard, added to the router's aliases. (Laravel's Middleware::alias() replaces the
        // whole list, so an alias set there would vanish when the application sets its own.)
        $this->app['router']->aliasMiddleware('install.step', EnsureInstallStep::class);

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        $this->commands([
            ApplyGuardsCommand::class,
            BackupCatchUpCommand::class,
            BackupCommand::class,
            BackupKeyCommand::class,
            BackupPruneCommand::class,
            BackupRestoreCommand::class,
            BackupVerifyCommand::class,
            ExportCommand::class,
            ImportCommand::class,
            PasswordResetCommand::class,
            SchedulerCommand::class,
            SchemaFingerprintCommand::class,
            SetupCodeCommand::class,
            UpdateBackupCommand::class,
            UpdateCommand::class,
            UpdateDiscardCommand::class,
            UpdateFinishCommand::class,
            UpdateStatusCommand::class,
        ]);

        // The daily backup and its catch-up. Something still has to run the scheduler: a cron
        // line that runs "php artisan schedule:run" every minute, or the desktop app's own.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            BackupSchedule::register($schedule);
        });

        AboutCommand::add('Anvil', fn () => [
            'Product' => Product::name(),
            'Product key' => Product::key(),
            'Default palette' => Palettes::default(),
        ]);

        $this->defineRateLimits();

        // The Backups page and everything it does are for the owner only (see Owner).
        Gate::define('manage-backups', static fn (Authenticatable $user): bool => Owner::is($user));

        // So is the Updates page: installing a version replaces the program everyone uses.
        Gate::define('manage-updates', static fn (Authenticatable $user): bool => Owner::is($user));

        // And the look for everyone (Settings > Appearance), which everyone sees.
        Gate::define('manage-appearance', static fn (Authenticatable $user): bool => Owner::is($user));

        // Export holds the whole database, every account's password hash included.
        Gate::define('manage-export', static fn (Authenticatable $user): bool => Owner::is($user));

        // General holds the install's time zone: what "today" is, for everyone.
        Gate::define('manage-general', static fn (Authenticatable $user): bool => Owner::is($user));

        // Security holds the app lock, one setting for everyone.
        Gate::define('manage-security', static fn (Authenticatable $user): bool => Owner::is($user));

        // Branding is the name, logo and accent color everyone sees.
        Gate::define('manage-branding', static fn (Authenticatable $user): bool => Owner::is($user));

        // After a migration run, record the live schema fingerprint.
        Event::listen(MigrationsEnded::class, [RecordSchemaFingerprint::class, 'handle']);

        // The layouts that show the brand get $brandLogo: the address of the logo to
        // show beside the name, or null (see BrandLogo for which logo wins); and the
        // product's icons: the small one for the sidebar, the mark and the tiled icon
        // for the pages without it (see ProductIcons).
        View::composer(['anvil-ui::layouts.app', 'anvil-ui::layouts.plain', 'anvil-ui::layouts.split'], function (ViewContract $view): void {
            // The lock page shows the product only: an uploaded logo is the business's own.
            $view->with('brandLogo', request()->routeIs('lock.*') ? null : BrandLogo::url());
            $view->with('brandIcon', ProductIcons::small());
            $view->with('brandMark', ProductIcons::mark());
        });

        // Every page: the favicon, the icon, Apple's icon and the web manifest.
        View::composer('anvil-ui::layouts.base', function (ViewContract $view): void {
            $view->with('headLinks', ProductIcons::headLinks());
        });

        // The sign-in panel's line: the product's summary, its accent word in the sidebar's accent.
        View::composer('anvil-ui::layouts.split', function (ViewContract $view): void {
            $view->with('promise', self::promise());
        });

        // The sidebar's backup line, for people who may manage backups; and the one small
        // line at the top of a printed page.
        // The top line's name of the business (or household), and the word under the signed-in
        // person's name: "Owner" for the owner (there are no other roles yet).
        View::composer('anvil-ui::layouts.app', function (ViewContract $view): void {
            $view->with('organizationName', self::organizationName());
            $view->with('signedInRole', Owner::is(auth()->user()) ? 'Owner' : null);
            $view->with('sidebarStatus', self::backupLine());
            $view->with('printLine', self::printLine());
            $view->with('appLock', self::appLock());
            $view->with('pageNotice', session(AppLock::RESEND_FLASH)
                ? 'The form you sent was not saved because '.config('anvil.name').' was locked. What you typed is filled in again where this page allows (passwords and files are not kept): check it and send it again.'
                : null);
        });
    }

    /**
     * The product's summary as HTML, with its accent word (words.summary_accent) in
     * <em>: the text is escaped first, so only that element is markup. Null when
     * there is no summary.
     */
    private static function promise(): ?HtmlString
    {
        $summary = trim((string) config('anvil.summary'));

        if ($summary === '') {
            return null;
        }

        $html = e($summary);
        $word = trim((string) config('anvil.words.summary_accent'));

        if ($word !== '') {
            $html = (string) preg_replace('/\b('.preg_quote(e($word), '/').')\b/u', '<em>$1</em>', $html, 1);
        }

        return new HtmlString($html);
    }

    /**
     * The line at the top of a printed page: whose page it is, the product, and the
     * day it was printed, on the install's own clock ("Juniper Lane Studio · Anvil
     * Books · Printed November 10, 2026"). It is not shown on a screen.
     */
    private static function printLine(): string
    {
        return implode(' · ', array_filter([self::organizationName(), Product::name(), 'Printed '.Clock::now()->format('F j, Y')]));
    }

    /** The business's (or household's) name from settings.json, or null. Never stops a page. */
    private static function organizationName(): ?string
    {
        try {
            $name = (new SettingsStore)->business()['name'] ?? null;
        } catch (Throwable) {
            $name = null;
        }

        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    /**
     * What the layout needs while the app lock is on (see its comment), or null
     * when it is off or nobody is signed in. Never stops a page.
     *
     * @return array{lockNow: string, seconds: int, status: string, page: string}|null
     */
    private static function appLock(): ?array
    {
        $user = auth()->user();
        $request = request();

        if ($user === null || ! $request->hasSession()) {
            return null;
        }

        try {
            $seconds = app(AppLock::class)->secondsLeft($request->session(), $user);
        } catch (Throwable) {
            return null;
        }

        if ($seconds === null) {
            return null;
        }

        return [
            'lockNow' => route('lock.now'),
            'seconds' => $seconds,
            'status' => route('lock.status'),
            'page' => route('lock.show'),
        ];
    }

    /**
     * The sidebar's backup line, or null for someone who may not manage backups (or
     * when it cannot be worked out, which never stops a page).
     *
     * @return array{text: string, link: string|null, href: string|null, tone: string|null}|null
     */
    private static function backupLine(): ?array
    {
        $user = auth()->user();

        if ($user === null || ! Gate::forUser($user)->allows('manage-backups')) {
            return null;
        }

        try {
            return BackupLine::describe(
                (new BackupRuns)->all(),
                (new KeySource)->isSet(),
                Clock::now(),
                route('backups.show', absolute: false),
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Limits per network address. A page that goes over them answers "Too many
     * requests" until the minute is up.
     *
     *  - install: every setup page and form, 60 a minute, for a person
     *    clicking through and going back.
     *  - install-code: entering the setup code, 5 a minute.
     *  - install-connection-test: "Test connection", 6 a minute, because each
     *    one makes the server open a connection elsewhere.
     *  - sign-in: posting the sign-in form, 20 a minute. Wrong passwords are
     *    also limited per account (see SignInRequest).
     *  - install-import: uploading an export on the setup page, 6 a minute,
     *    because each one makes the server open and read a whole ZIP file.
     *  - install-restore: uploading a backup on the setup page, 6 a minute,
     *    because each one makes the server open and decrypt a whole backup
     *    (and a passphrase costs memory and time to turn into a key).
     *  - export: downloading an export (Settings > Export), 6 a minute per
     *    signed-in person, because each one reads the whole database.
     *  - backup-download: downloading a backup (Settings > Backups), 6 a minute
     *    per signed-in person.
     *  - backup-now: "Back up now" and "Create a key file" (Settings > Backups),
     *    3 a minute per signed-in person, because each backup reads the whole
     *    database and writes a file.
     *  - backup-key-copy: downloading a copy of the key file, 5 a minute per
     *    signed-in person (wrong passwords are also limited in the controller:
     *    five in 15 minutes).
     *  - backup-key-saved: "I have saved a copy", 10 a minute per signed-in person.
     *  - update: preparing, installing or discarding an update (Settings >
     *    Updates), 3 a minute per signed-in person, because preparing reads and
     *    unpacks a whole package and installing restarts the app.
     *  - app-lock: the password on the lock page, 10 a minute per signed-in
     *    person (wrong passwords are also counted per account: five in 15
     *    minutes sign the person out; see Anvil\Platform\Lock\AppLock). Changing
     *    the password (Settings > Security) shares the limit, as it shares the count.
     *  - password-reset: the desktop app's page that resets a forgotten password, 30
     *    a minute, pages and forms together. The browser that was let in has a count of
     *    its own, and so have requests that another site's page made (the browser marks
     *    them), so neither a web page nor another program can use up the owner's.
     *  - password-reset-open: the address the local page sends its one-time pass to, 30
     *    a minute, for wrong ones only. The right one is always let through: it is too
     *    long to guess, so this limit is about the work, not about guessing.
     */
    private function defineRateLimits(): void
    {
        RateLimiter::for('install', fn (Request $request) => Limit::perMinute(60)->by((string) $request->ip()));
        RateLimiter::for('install-code', fn (Request $request) => Limit::perMinute(5)->by((string) $request->ip()));
        RateLimiter::for('install-connection-test', fn (Request $request) => Limit::perMinute(6)->by((string) $request->ip()));
        RateLimiter::for('install-import', fn (Request $request) => Limit::perMinute(6)->by((string) $request->ip()));
        RateLimiter::for('install-restore', fn (Request $request) => Limit::perMinute(6)->by((string) $request->ip()));
        RateLimiter::for('sign-in', fn (Request $request) => Limit::perMinute(20)->by((string) $request->ip()));
        RateLimiter::for('export', fn (Request $request) => Limit::perMinute(6)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('backup-download', fn (Request $request) => Limit::perMinute(6)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('backup-now', fn (Request $request) => Limit::perMinute(3)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('backup-key-copy', fn (Request $request) => Limit::perMinute(5)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('backup-key-saved', fn (Request $request) => Limit::perMinute(10)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('update', fn (Request $request) => Limit::perMinute(3)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(30)->by(implode('|', [
            ResetPass::current($request) === null ? 'anyone '.$request->ip() : 'let in '.$request->session()->getId(),
            in_array($request->headers->get('Sec-Fetch-Site'), ['cross-site', 'same-site'], true) ? 'from a page elsewhere' : 'own',
        ])));
        RateLimiter::for('password-reset-open', fn (Request $request) => ResetPass::isGood($request, $request->post(ResetPassPage::FIELD))
            ? Limit::none()
            : Limit::perMinute(30)->by((string) $request->ip()));
        RateLimiter::for('app-lock', fn (Request $request) => Limit::perMinute(10)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
