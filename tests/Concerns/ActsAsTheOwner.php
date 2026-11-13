<?php

namespace Tests\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * For tests of what Settings > Branding and Settings > Export do, which only
 * the owner may use: the person signed in at the start of the test counts as
 * the owner of those two pages.
 *
 * The owner is really the first account in the `users` table (see
 * Anvil\Platform\Support\Owner), and the person a test starts with is not saved
 * in a database (see Tests\TestCase::signedInUser()), so tests that have no
 * tables can open pages. This trait answers the two gates for that one person,
 * and for no one else, so these tests still need no database.
 *
 * Who may and may not use the pages is tested with real accounts in
 * Tests\Feature\OwnerOnlySettingsTest. Do not use this trait there.
 */
trait ActsAsTheOwner
{
    /** Laravel calls this before each test, because of the trait's name. */
    protected function setUpActsAsTheOwner(): void
    {
        $owner = (string) $this->signedInUser()->getAuthIdentifier();

        Gate::before(static function (Authenticatable $user, string $ability) use ($owner): ?bool {
            if (in_array($ability, ['manage-branding', 'manage-export'], true) && (string) $user->getAuthIdentifier() === $owner) {
                return true;
            }

            return null;
        });
    }
}
