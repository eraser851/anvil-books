<?php

namespace Anvil\Platform;

/**
 * The outcome of trying a database connection: worked or not, and a message in
 * plain language that is safe to show. The message never contains the password
 * or the raw error from the database driver.
 */
final class ConnectionTestResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly string $message,
    ) {}

    public static function success(string $message): self
    {
        return new self(true, $message);
    }

    public static function failure(string $message): self
    {
        return new self(false, $message);
    }
}
