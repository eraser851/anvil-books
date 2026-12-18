<?php

namespace App\Ledger;

use App\Ledger\YearCloseChecks\FingerprintCheckPasses;
use App\Ledger\YearCloseChecks\NoDraftDatedInYear;
use App\Ledger\YearCloseChecks\OpeningEntryExists;
use App\Ledger\YearCloseChecks\TrialBalanceBalances;
use Illuminate\Contracts\Container\Container;

/**
 * The year close checklist (the framework plan's section F): the trial
 * balance balances, no draft is dated in the year, the opening entry exists,
 * and the ledger check passes. The built-in items are registered the same way
 * a later version registers its own; one instance lives in the container.
 * Items are named by class and made by the container when the checklist runs.
 */
final class YearCloseChecks
{
    /** @var list<class-string<YearCloseCheck>|YearCloseCheck> */
    private array $checks = [];

    public function __construct(private readonly Container $container)
    {
        $this->register(TrialBalanceBalances::class);
        $this->register(NoDraftDatedInYear::class);
        $this->register(OpeningEntryExists::class);
        $this->register(FingerprintCheckPasses::class);
    }

    /** @param class-string<YearCloseCheck>|YearCloseCheck $check */
    public function register(string|YearCloseCheck $check): void
    {
        $this->checks[] = $check;
    }

    /** @return list<YearCloseCheck> */
    public function all(): array
    {
        return array_map(fn (string|YearCloseCheck $check): YearCloseCheck => is_string($check) ? $this->container->make($check) : $check, $this->checks);
    }
}
