<?php

namespace Anvil\Platform;

/**
 * The details of a MySQL or MariaDB server to connect to, as typed into the
 * setup wizard.
 *
 * The password is kept out of the way on purpose: it is private, it is hidden
 * from `var_dump`, and it is marked sensitive so PHP leaves it out of stack
 * traces. Read it with password() only at the moment of connecting.
 */
final class DatabaseTarget
{
    /** What a host name or address may look like: letters, digits, dots, dashes, colons (IPv6) and underscores. */
    public const HOST_PATTERN = '/^[A-Za-z0-9._:-]{1,255}$/D';

    /** What a database name may look like. No spaces, quotes or semicolons. */
    public const DATABASE_PATTERN = '/^[A-Za-z0-9_$.-]{1,64}$/D';

    private readonly string $password;

    public function __construct(
        public readonly string $driver,
        public readonly string $host,
        public readonly int $port,
        public readonly string $database,
        public readonly string $username,
        #[\SensitiveParameter] string $password,
    ) {
        $this->password = $password;
    }

    public function password(): string
    {
        return $this->password;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'driver' => $this->driver,
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'username' => $this->username,
            'password' => '(hidden)',
        ];
    }
}
