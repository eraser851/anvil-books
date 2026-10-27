<?php

namespace Anvil\Ui;

use Anvil\Ui\Console\ContrastCommand;
use Anvil\Ui\Console\RampCommand;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * The design system, for an application on the shared platform (see
 * docs/shared-platform.md). An application lists this provider in
 * bootstrap/providers.php. It brings:
 *
 *  - the defaults in config/anvil.php of this package (the palettes, Follow
 *    Omarchy, and the navigation the layout shows when the application names none);
 *  - the views, as anvil-ui::... (the layouts base, app, plain and split, the error
 *    summary and the illustrations, and Settings > Appearance), and the
 *    <x-anvil-ui::field> component;
 *  - Settings > Appearance, the look for everyone, and the stylesheets of the Custom
 *    theme, the look for everyone and Follow Omarchy (routes/web.php);
 *  - the commands anvil:contrast and anvil:ramp.
 *
 * Every layout gets $appearance: the mode, palette and fonts the page is drawn
 * with, read from the request's cookies and the look for everyone.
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

        $this->commands([ContrastCommand::class, RampCommand::class]);

        View::composer('anvil-ui::layouts.*', function (ViewContract $view): void {
            $view->with('appearance', RequestAppearance::from(request()));
        });
    }
}
