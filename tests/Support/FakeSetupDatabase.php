<?php

namespace Tests\Support;

use Anvil\Platform\Install\SetupDatabase;

/**
 * Stands in for SetupDatabase in the setup wizard's tests. It records the
 * database chosen in the wizard, which is not a real one in these tests, and
 * gets the test database ready instead, so the owner is made where the test
 * can see it.
 *
 * The real SetupDatabase is tested in InstallChosenDatabaseTest.
 */
final class FakeSetupDatabase extends SetupDatabase
{
    /** @var list<array<string, string|int>|null> what each call was asked to prepare */
    public array $prepared = [];

    public function prepare(?array $database): string
    {
        $this->prepared[] = $database;

        return parent::prepare(null);
    }
}
