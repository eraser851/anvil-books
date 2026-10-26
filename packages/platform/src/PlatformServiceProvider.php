<?php

namespace Anvil\Platform;

use Anvil\Core\Product;
use Anvil\Core\RecordSchemaFingerprint;
use Anvil\Platform\Backup\BackupSchedule;
use Anvil\Platform\Console\Commands\ApplyGuardsCommand;
use Anvil\Platform\Console\Commands\BackupCatchUpCommand;
use Anvil\Platform\Console\Commands\BackupCommand;
use Anvil\Platform\Console\Commands\BackupKeyCommand;
use Anvil\Platform\Console\Commands\BackupPruneCommand;
use Anvil\Platform\Console\Commands\BackupRestoreCommand;
use Anvil\Platform\Console\Commands\BackupVerifyCommand;
use Anvil\Platform\Console\Commands\ExportCommand;
use Anvil\Platform\Console\Commands\ImportCommand;
use Anvil\Platform\Console\Commands\SchedulerCommand;
use Anvil\Platform\Console\Commands\SchemaFingerprintCommand;
use Anvil\Platform\Console\Commands\SetupCodeCommand;
use Anvil\Platform\Console\Commands\UpdateBackupCommand;
use Anvil\Platform\Console\Commands\UpdateCommand;
use Anvil\Platform\Console\Commands\UpdateDiscardCommand;
use Anvil\Platform\Console\Commands\UpdateFinishCommand;
use Anvil\Platform\Console\Commands\UpdateStatusCommand;
use Anvil\Platform\Http\Middleware\EnsureInstallStep;
use Anvil\Platform\Support\BrandLogo;
use Anvil\Platform\Support\LiveConfiguration;
use Anvil\Platform\Support\Owner;
use Anvil\Platform\Update\UpdateTarget;
use Anvil\Ui\InstallAccent;
use Anvil\Ui\Palettes;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * The shared platform, for an application on it (see docs/shared-platform.md).
 * An application lists this provider in bootstrap/providers.php, after
 * Anvil\Ui\UiServiceProvider, and hands its middleware and exception handling
 * to Anvil\Platform\Wiring in bootstrap/app.php. It brings:
 *
 *  - the defaults in config/anvil.php of this package (the data folder,
 *    backups, updates, payments, the logo and the setup steps);
 *  - the settings that come from the data folder (see LiveConfiguration);
 *  - the views, as anvil-platform::...;
 *  - the pages in routes/web.php of this package, with their rate limits;
 *  - the commands, and the daily backup and its catch-up in Laravel's scheduler;
 *  - who may use the Backups and Updates pages (the owner; see Owner);
 *  - the health check at /up;
 *  - the install's accent color for the design system (Settings > Branding);
 *  - the schema fingerprint recorded after every migration run.
 */
class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/anvil.php', 'anvil');

        // The Custom theme starts from the accent saved in Settings > Branding.
        $this->app->bind(InstallAccent::class, Branding::class);

        // The setup wizard tests a database connection through this interface,
        // so tests can swap in a fake.
        $this->app->bind(ConnectionTester::class, fn (): ConnectionTester => new PdoConnectionTester);

        // The application key, the database setup chose, and where rate limits
        // are counted before setup: read from the data folder, before anything
        // connects or encrypts.
        LiveConfiguration::apply($this->app);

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

        // After a migration run, record the live schema fingerprint.
        Event::listen(MigrationsEnded::class, [RecordSchemaFingerprint::class, 'handle']);

        // The two layouts that show the brand get $brandLogo: the address of the
        // logo to show beside the name, or null (see BrandLogo for which logo wins).
        View::composer(['anvil-ui::layouts.app', 'anvil-ui::layouts.plain'], function (ViewContract $view): void {
            $view->with('brandLogo', BrandLogo::url());
        });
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
    }
}
