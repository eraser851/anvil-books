<?php

namespace Tests\Concerns;

/**
 * For tests of signing in and out: the application is installed, but nobody is
 * signed in when the test starts.
 *
 * Without this trait, Tests\TestCase signs a person in at the start of every
 * test on an installed application, which is what almost all tests want.
 */
trait StartsSignedOut
{
    protected function startsSignedIn(): bool
    {
        return false;
    }
}
