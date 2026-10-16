<?php

namespace Tests\Concerns;

/**
 * For tests of the setup wizard: the application starts the test as it is
 * before first-run setup, with an empty data folder and no install marker.
 *
 * Without this trait, Tests\TestCase marks every test's application as
 * installed, which is what almost all tests want.
 */
trait StartsUninstalled
{
    protected function startsInstalled(): bool
    {
        return false;
    }
}
