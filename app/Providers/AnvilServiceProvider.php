<?php

namespace App\Providers;

use Anvil\Core\Product;
use Anvil\Core\RecordSchemaFingerprint;
use Anvil\Platform\ConnectionTester;
use Anvil\Platform\PdoConnectionTester;
use Anvil\Ui\Palettes;
use App\Support\BrandLogo;
use App\Support\LiveConfiguration;
use App\Support\Owner;
use App\Support\RequestAppearance;
use App\Update\UpdateTarget;
use Illuminate\Cache\RateLimiting\Limit;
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

class AnvilServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The setup wizard tests a database connection through this interface,
        // so tests can swap in a fake.
        $this->app->bind(ConnectionTester::class, fn (): ConnectionTester => new PdoConnectionTester);

        // The kind of computer this is, for the updater (a test binds another one).
        $this->app->singleton(UpdateTarget::class, fn (): UpdateTarget => UpdateTarget::current());

        // The application key, the database setup chose, and where rate limits
        // are counted before setup: read from the data folder, before anything
        // connects or encrypts.
        LiveConfiguration::apply($this->app);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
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

        // Every layout gets $appearance: the mode, palette and fonts the page
        // is drawn with, read from the request's cookies.
        View::composer('layouts.*', function (ViewContract $view): void {
            $view->with('appearance', RequestAppearance::from(request()));
        });

        // The two layouts that show the brand get $brandLogo: the address of the
        // logo to show beside the name, or null (see BrandLogo for which logo wins).
        View::composer(['layouts.app', 'layouts.plain'], function (ViewContract $view): void {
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
