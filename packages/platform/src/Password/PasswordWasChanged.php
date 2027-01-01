<?php

namespace Anvil\Platform\Password;

/**
 * Someone signed in changed their own password (Settings > Security). Told to the
 * product inside the transaction that replaces the password, so that its history can
 * have a line of it: a listener that fails takes the change back. It never holds a
 * password or a hash.
 */
final readonly class PasswordWasChanged
{
    public function __construct(public int $userId, public string $name) {}
}
