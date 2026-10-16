<?php

namespace App\Providers;

use Anvil\Core\Product;
use Anvil\Core\RecordSchemaFingerprint;
use Anvil\Platform\ConnectionTester;
use Anvil\Platform\PdoConnectionTester;
use Anvil\Ui\Palettes;
use App\Support\RequestAppearance;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Event;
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

        // After a migration run, record the live schema fingerprint.
        Event::listen(MigrationsEnded::class, [RecordSchemaFingerprint::class, 'handle']);

        // Every layout gets $appearance: the mode, palette and fonts the page
        // is drawn with, read from the request's cookies.
        View::composer('layouts.*', function (ViewContract $view): void {
            $view->with('appearance', RequestAppearance::from(request()));
        });
    }
}
