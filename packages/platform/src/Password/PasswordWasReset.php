<?php

namespace Anvil\Platform\Password;

/**
 * A forgotten password was reset, by nobody who was signed in. Told to the product as
 * PasswordWasChanged is, with how it was done: one of SetPassword's three.
 */
final readonly class PasswordWasReset
{
    public function __construct(public int $userId, public string $name, public string $how) {}
}
