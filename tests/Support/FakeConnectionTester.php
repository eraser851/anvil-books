<?php

namespace Tests\Support;

use Anvil\Platform\ConnectionTester;
use Anvil\Platform\ConnectionTestResult;
use Anvil\Platform\DatabaseTarget;
use Throwable;

/**
 * A stand-in for the real connection test, so wizard tests need no database
 * server. It answers with the result it was given (or throws the error it was
 * given), and remembers every target it was asked about.
 */
final class FakeConnectionTester implements ConnectionTester
{
    /** @var list<DatabaseTarget> */
    public array $targets = [];

    private function __construct(
        private readonly ?ConnectionTestResult $result,
        private readonly ?Throwable $error,
    ) {}

    public static function succeeding(string $message = 'Connected. The server accepted these details.'): self
    {
        return new self(ConnectionTestResult::success($message), null);
    }

    public static function failing(string $message = 'The server refused the user name or the password.'): self
    {
        return new self(ConnectionTestResult::failure($message), null);
    }

    /** A tester that breaks, the way a driver error would. */
    public static function throwing(Throwable $error): self
    {
        return new self(null, $error);
    }

    public function test(DatabaseTarget $target): ConnectionTestResult
    {
        $this->targets[] = $target;

        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->result;
    }
}
