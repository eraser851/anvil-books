<?php

namespace Tests\Unit;

use Anvil\Platform\DatabaseTarget;
use Anvil\Platform\PdoConnectionTester;
use Closure;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The real connection tester, run with a stand-in for the PDO connection, so
 * no database server is involved. These prove the wording and that nothing the
 * driver says (or the password) reaches the result.
 */
class PdoConnectionTesterTest extends TestCase
{
    private const SECRET = 'Zx9-database-pass-Qw3';

    private function target(string $driver = 'mysql', string $host = 'db.example.test', int $port = 3307, string $database = 'books_db'): DatabaseTarget
    {
        return new DatabaseTarget($driver, $host, $port, $database, 'books_user', self::SECRET);
    }

    /** @param  Closure(string, string, string, array<int, mixed>): PDO  $connector */
    private function tester(Closure $connector): PdoConnectionTester
    {
        return new PdoConnectionTester($connector);
    }

    private function throwing(PDOException $exception): PdoConnectionTester
    {
        return $this->tester(static function () use ($exception): never {
            throw $exception;
        });
    }

    public function test_a_connection_that_works_is_reported_and_given_the_right_details(): void
    {
        $seen = [];

        $result = $this->tester(function (string $dsn, string $user, string $password, array $options) use (&$seen): PDO {
            $seen = compact('dsn', 'user', 'password', 'options');

            return new PDO('sqlite::memory:');
        })->test($this->target());

        $this->assertTrue($result->ok);
        $this->assertSame('Connected. The server accepted these details.', $result->message);
        $this->assertSame('mysql:host=db.example.test;port=3307;dbname=books_db;charset=utf8mb4', $seen['dsn']);
        $this->assertSame('books_user', $seen['user']);
        $this->assertSame(self::SECRET, $seen['password']);
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $seen['options'][PDO::ATTR_ERRMODE]);
        $this->assertSame(5, $seen['options'][PDO::ATTR_TIMEOUT]);
    }

    public function test_mariadb_is_tested_the_same_way(): void
    {
        $result = $this->tester(fn (): PDO => new PDO('sqlite::memory:'))->test($this->target('mariadb'));

        $this->assertTrue($result->ok);
    }

    public function test_the_server_is_asked_one_question(): void
    {
        $pdo = new class('sqlite::memory:') extends PDO
        {
            /** @var list<string> */
            public array $asked = [];

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                $this->asked[] = $query;

                return parent::query($query);
            }
        };

        $this->tester(fn (): PDO => $pdo)->test($this->target());

        $this->assertSame(['SELECT 1'], $pdo->asked);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function driverErrors(): array
    {
        return [
            'wrong user or password' => [1045, 'The server refused the user name or the password.'],
            'user not allowed on the database' => [1044, 'That user is not allowed to use this database.'],
            'no such database' => [1049, 'The server answered, but it has no database with that name.'],
            'host not allowed' => [1130, 'The server does not accept connections from this computer.'],
            'cannot connect' => [2002, 'The server could not be reached. Check the host name and the port, and that the server is running.'],
            'connection refused' => [2003, 'The server could not be reached. Check the host name and the port, and that the server is running.'],
            'unknown host' => [2005, 'The server could not be reached. Check the host name and the port, and that the server is running.'],
            'lost the server' => [2013, 'The server could not be reached. Check the host name and the port, and that the server is running.'],
            'anything else' => [1234, 'The connection did not work. Check each value and try again.'],
        ];
    }

    #[DataProvider('driverErrors')]
    public function test_a_failure_is_explained_in_plain_language_from_the_error_number(int $number, string $sentence): void
    {
        $exception = new PDOException("SQLSTATE[HY000] [{$number}] Access denied for user 'books_user'@'10.0.0.5' (using password: YES) ".self::SECRET);
        $exception->errorInfo = ['HY000', $number, 'raw driver text '.self::SECRET];

        $result = $this->throwing($exception)->test($this->target());

        $this->assertFalse($result->ok);
        $this->assertSame($sentence, $result->message);
    }

    #[DataProvider('driverErrors')]
    public function test_the_error_number_is_found_in_the_message_when_there_is_no_error_info(int $number, string $sentence): void
    {
        // A failed connection reports its number only inside the text.
        $exception = new PDOException("SQLSTATE[HY000] [{$number}] some text ".self::SECRET, 0);

        $result = $this->throwing($exception)->test($this->target());

        $this->assertSame($sentence, $result->message);
    }

    public function test_a_numeric_exception_code_is_used_too(): void
    {
        $result = $this->throwing(new PDOException('raw text', 1045))->test($this->target());

        $this->assertSame('The server refused the user name or the password.', $result->message);
    }

    public function test_the_result_never_contains_the_password_or_the_raw_error(): void
    {
        $exception = new PDOException("SQLSTATE[HY000] [1045] Access denied for user 'books_user'@'10.0.0.5' (using password: YES) ".self::SECRET);

        foreach ([$exception, new RuntimeException('totally unexpected '.self::SECRET)] as $error) {
            $tester = $this->tester(static function () use ($error): never {
                throw $error;
            });

            $message = $tester->test($this->target())->message;

            $this->assertStringNotContainsString(self::SECRET, $message);
            $this->assertStringNotContainsString('Access denied', $message);
            $this->assertStringNotContainsString('10.0.0.5', $message);
            $this->assertStringNotContainsString('books_user', $message);
            $this->assertStringNotContainsString('db.example.test', $message);
        }
    }

    public function test_an_error_that_is_not_a_pdo_error_is_a_plain_failure(): void
    {
        $result = $this->tester(static function (): never {
            throw new RuntimeException('boom');
        })->test($this->target());

        $this->assertFalse($result->ok);
        $this->assertSame('The connection did not work. Check each value and try again.', $result->message);
    }

    public function test_a_failure_while_asking_the_question_is_a_failure_too(): void
    {
        // A connector that hands back a connection that then fails on SELECT 1.
        $broken = new class('sqlite::memory:') extends PDO
        {
            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                throw new PDOException('server has gone away Zx9-database-pass-Qw3', 2006);
            }
        };

        $result = $this->tester(fn (): PDO => $broken)->test($this->target());

        $this->assertFalse($result->ok);
        $this->assertStringNotContainsString(self::SECRET, $result->message);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unsafeNames(): array
    {
        return [
            'a host that adds a setting' => ['db.example.test;dbname=other', 'books_db'],
            'a host with a space' => ['db example', 'books_db'],
            'an empty host' => ['', 'books_db'],
            'a database that adds a setting' => ['db.example.test', 'books;charset=latin1'],
            'a database with a quote' => ['db.example.test', "bo'oks"],
            'an empty database' => ['db.example.test', ''],
            'a host ending in a newline' => ["db.example.test\n", 'books_db'],
            'a database ending in a newline' => ['db.example.test', "books_db\n"],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function test_a_host_or_database_that_could_change_the_connection_string_is_refused_before_connecting(string $host, string $database): void
    {
        $connected = false;

        $result = $this->tester(function () use (&$connected): PDO {
            $connected = true;

            return new PDO('sqlite::memory:');
        })->test($this->target('mysql', $host, 3306, $database));

        $this->assertFalse($result->ok);
        $this->assertFalse($connected);
        $this->assertSame('The host name or the database name has a character that is not allowed.', $result->message);
    }

    public function test_an_ipv6_address_is_a_fine_host(): void
    {
        $this->assertTrue($this->tester(fn (): PDO => new PDO('sqlite::memory:'))->test($this->target('mysql', '::1'))->ok);
    }

    public function test_a_bad_port_is_refused_before_connecting(): void
    {
        $connected = false;
        $tester = $this->tester(function () use (&$connected): PDO {
            $connected = true;

            return new PDO('sqlite::memory:');
        });

        foreach ([0, 65536, -1] as $port) {
            $result = $tester->test($this->target('mysql', 'db.example.test', $port));

            $this->assertFalse($result->ok);
            $this->assertSame('The port must be a number from 1 to 65535.', $result->message);
        }

        $this->assertFalse($connected);
    }

    public function test_only_mysql_and_mariadb_can_be_tested(): void
    {
        $result = $this->tester(fn (): PDO => new PDO('sqlite::memory:'))->test($this->target('sqlite'));

        $this->assertFalse($result->ok);
        $this->assertSame('Only MySQL and MariaDB connections can be tested.', $result->message);
    }

    public function test_the_password_is_hidden_from_a_dump_of_the_target(): void
    {
        $target = $this->target();

        ob_start();
        var_dump($target);
        $dump = (string) ob_get_clean();

        $this->assertStringNotContainsString(self::SECRET, $dump);
        $this->assertStringContainsString('(hidden)', $dump);
        $this->assertSame(self::SECRET, $target->password());
    }
}
