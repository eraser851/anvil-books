<?php

namespace Anvil\Platform;

/**
 * Tries to connect to a database server with the details a person entered.
 *
 * It is an interface so the setup wizard can be tested without a server: the
 * application binds PdoConnectionTester, and tests bind a fake.
 *
 * An implementation must not throw for an ordinary failure (wrong password,
 * unreachable server): it returns ConnectionTestResult::failure() with a plain
 * sentence. The sentence must not contain the password or the driver's raw
 * error text.
 */
interface ConnectionTester
{
    public function test(DatabaseTarget $target): ConnectionTestResult;
}
