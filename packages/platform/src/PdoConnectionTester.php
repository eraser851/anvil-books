<?php

namespace Anvil\Platform;

use Closure;
use PDO;
use PDOException;
use Throwable;

/**
 * Tests a MySQL or MariaDB connection by opening a PDO connection and asking
 * the server one trivial question (SELECT 1). Nothing is created or changed.
 *
 * Failures come back as a short sentence for a person. The text the database
 * driver produced is never shown or logged: it can name the user and the host,
 * so only the error number is read, to pick the right sentence.
 *
 * A connector can be passed in to replace the real PDO connection. Tests use
 * that to run this class without a server.
 */
final class PdoConnectionTester implements ConnectionTester
{
    private const SERVER_UNREACHABLE = 'The server could not be reached. Check the host name and the port, and that the server is running.';

    /**
     * @param  (Closure(string, string, string, array<int, mixed>): PDO)|null  $connector  receives the DSN, user name, password and PDO options
     */
    public function __construct(private readonly ?Closure $connector = null) {}

    public function test(DatabaseTarget $target): ConnectionTestResult
    {
        if (! in_array($target->driver, ['mysql', 'mariadb'], true)) {
            return ConnectionTestResult::failure('Only MySQL and MariaDB connections can be tested.');
        }

        // These go into the connection string, so a stray ";" or "=" could add
        // settings of its own. The wizard already refuses them; this is the second lock.
        if (preg_match(DatabaseTarget::HOST_PATTERN, $target->host) !== 1 || preg_match(DatabaseTarget::DATABASE_PATTERN, $target->database) !== 1) {
            return ConnectionTestResult::failure('The host name or the database name has a character that is not allowed.');
        }

        if ($target->port < 1 || $target->port > 65535) {
            return ConnectionTestResult::failure('The port must be a number from 1 to 65535.');
        }

        if ($this->connector === null && ! extension_loaded('pdo_mysql')) {
            return ConnectionTestResult::failure('This PHP cannot talk to MySQL or MariaDB because its pdo_mysql extension is switched off. Ask your host to turn it on.');
        }

        $connect = $this->connector ?? static fn (string $dsn, string $username, #[\SensitiveParameter] string $password, array $options): PDO => new PDO($dsn, $username, $password, $options);

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $target->host, $target->port, $target->database);

        try {
            $pdo = $connect($dsn, $target->username, $target->password(), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);

            $pdo->query('SELECT 1');
        } catch (PDOException $exception) {
            return ConnectionTestResult::failure(self::explain($exception));
        } catch (Throwable) {
            return ConnectionTestResult::failure('The connection did not work. Check each value and try again.');
        }

        return ConnectionTestResult::success('Connected. The server accepted these details.');
    }

    /** A plain sentence for the error number inside the exception. */
    private static function explain(PDOException $exception): string
    {
        $code = is_array($exception->errorInfo) && isset($exception->errorInfo[1])
            ? (int) $exception->errorInfo[1]
            : (is_int($exception->getCode()) ? $exception->getCode() : 0);

        // A failed connection reports its number only inside the text: "SQLSTATE[HY000] [1045] ...".
        if ($code === 0 && preg_match('/\[(\d{3,4})\]/', $exception->getMessage(), $match) === 1) {
            $code = (int) $match[1];
        }

        return match ($code) {
            1045 => 'The server refused the user name or the password.',
            1044 => 'That user is not allowed to use this database.',
            1049 => 'The server answered, but it has no database with that name.',
            1130 => 'The server does not accept connections from this computer.',
            2002, 2003, 2005, 2013 => self::SERVER_UNREACHABLE,
            default => 'The connection did not work. Check each value and try again.',
        };
    }
}
