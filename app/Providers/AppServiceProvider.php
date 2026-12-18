<?php

namespace App\Providers;

use App\Console\Commands\LedgerCheckCommand;
use App\Ledger\FiscalYear;
use App\Ledger\Gates;
use App\Ledger\PostingChecks;
use App\Ledger\Sequences;
use App\Ledger\YearCloseChecks;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The ledger's registries: one of each, which a later version extends from its own provider
        // (a sequence and the kind it numbers, a posting rule, a year close checklist item).
        $this->app->singleton(Sequences::class);
        $this->app->singleton(PostingChecks::class);
        $this->app->singleton(YearCloseChecks::class);
        // January until setup asks the fiscal year's first month.
        $this->app->singleton(FiscalYear::class, static fn (): FiscalYear => new FiscalYear(1));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gates::define();

        if ($this->app->runningInConsole()) {
            $this->commands([LedgerCheckCommand::class]);
        }
    }
}
