<?php

namespace Anvil\Ui;

use Anvil\Ui\Console\ContrastCommand;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * The design system, for an application on the shared platform (see
 * docs/shared-platform.md). An application lists this provider in
 * bootstrap/providers.php. It brings:
 *
 *  - the defaults in config/anvil.php of this package (the palettes, and the
 *    navigation the layout shows when the application names none);
 *  - the views, as anvil-ui::... (the layouts base, app and plain, and
 *    Settings > Appearance), and the <x-anvil-ui::field> component;
 *  - Settings > Appearance and the Custom theme's stylesheet (routes/web.php);
 *  - the command anvil:contrast.
 *
 * Every layout gets $appearance: the mode, palette and fonts the page is drawn
 * with, read from the request's cookies.
 */
class UiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/anvil.php', 'anvil');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'anvil-ui');
        Blade::anonymousComponentPath(__DIR__.'/../resources/views/components', 'anvil-ui');

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        $this->commands([ContrastCommand::class]);

        View::composer('anvil-ui::layouts.*', function (ViewContract $view): void {
            $view->with('appearance', RequestAppearance::from(request()));
        });
    }
}
