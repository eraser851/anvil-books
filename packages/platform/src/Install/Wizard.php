<?php

namespace Anvil\Platform\Install;

use Anvil\Platform\SetupCode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * What the setup wizard has collected so far, and which step comes next.
 *
 * Each step keeps its part under the session key "install". The session holds
 * no secret in plain text:
 *
 *  - the database password is encrypted (key "secret"), and is read back only
 *    to test a connection or to write the settings file at the end;
 *  - the owner's password is stored as a bcrypt hash, never as typed.
 *
 * The steps run in a fixed order: welcome, database, owner, then the product's own
 * steps (see SetupSteps; in Books the business and the chart of accounts), then the
 * review ("done"). A step is open only when every step before it is done, so a later address typed by hand sends the person back to the first
 * step that is still missing. Before any step opens, the setup code has to be
 * entered on the welcome page (see Anvil\Platform\SetupCode); the session keeps
 * a fingerprint of the code, never the code.
 */
final class Wizard
{
    private const KEY = 'install';

    public function __construct(private readonly Session $session) {}

    public static function for(Request $request): self
    {
        return new self($request->session());
    }

    /** The route name of a step. */
    public static function route(string $step): string
    {
        return 'install.'.$step;
    }

    /**
     * Every page, in order. "welcome" collects nothing.
     *
     * @return list<string>
     */
    public static function steps(): array
    {
        return ['welcome', ...self::collecting(), 'done'];
    }

    /**
     * The steps that collect something. The wizard is finished when all of these are stored.
     *
     * @return list<string>
     */
    public static function collecting(): array
    {
        return ['database', 'owner', ...SetupSteps::names()];
    }

    /** How many numbered steps there are (database to review). */
    public static function total(): int
    {
        return count(self::steps()) - 1;
    }

    /** "Step 2" for the owner step: its place among the numbered steps. "welcome" is 0. */
    public static function number(string $step): int
    {
        $index = array_search($step, self::steps(), true);

        return is_int($index) ? $index : 0;
    }

    /** The step after this one ("done" after the last one that collects something). */
    public static function next(string $step): string
    {
        $steps = self::steps();
        $index = array_search($step, $steps, true);

        return is_int($index) && isset($steps[$index + 1]) ? $steps[$index + 1] : 'done';
    }

    /** The step before this one ("welcome" before the first). */
    public static function previous(string $step): string
    {
        $steps = self::steps();
        $index = array_search($step, $steps, true);

        return is_int($index) && $index > 0 ? $steps[$index - 1] : 'welcome';
    }

    /** Whether the setup code was entered in this session, and is still the current code. */
    public function isUnlocked(SetupCode $code): bool
    {
        $fingerprint = $code->fingerprint();
        $entered = $this->session->get(self::KEY.'.unlocked');

        return $fingerprint !== null && is_string($entered) && hash_equals($fingerprint, $entered);
    }

    /** Remember that the setup code was entered. */
    public function unlock(SetupCode $code): void
    {
        $this->session->put(self::KEY.'.unlocked', $code->fingerprint());
    }

    /**
     * Whether the environment names the database, so the database step only
     * says which one it is instead of asking (see config/anvil.php).
     */
    public static function databaseIsChosenByEnvironment(): bool
    {
        return (bool) config('anvil.database_from_environment');
    }

    /**
     * The kind of database the environment names, for the person to read:
     * "SQLite", "MySQL", "MariaDB", or the driver's own name.
     */
    public static function environmentDatabaseLabel(): string
    {
        $driver = (string) config('database.connections.'.config('database.default').'.driver');

        return match ($driver) {
            'sqlite' => 'SQLite',
            'mysql' => 'MySQL',
            'mariadb' => 'MariaDB',
            default => $driver,
        };
    }

    /**
     * What a step stored, or null if it has not been completed.
     *
     * @return array<string, mixed>|null
     */
    public function data(string $step): ?array
    {
        $data = $this->session->get(self::KEY.'.steps.'.$step);

        return is_array($data) ? $data : null;
    }

    /**
     * Store a completed step.
     *
     * @param  array<string, mixed>  $data
     */
    public function remember(string $step, array $data): void
    {
        $this->session->put(self::KEY.'.steps.'.$step, $data);
    }

    /**
     * What a step was last given without being completed (for example the
     * database values after "Test connection"). It never opens a later step.
     *
     * @return array<string, mixed>|null
     */
    public function draft(string $step): ?array
    {
        $data = $this->session->get(self::KEY.'.drafts.'.$step);

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function rememberDraft(string $step, array $data): void
    {
        $this->session->put(self::KEY.'.drafts.'.$step, $data);
    }

    /** The first step that is not finished, or "done" when all the collecting steps are stored. */
    public function firstIncomplete(): string
    {
        foreach (self::collecting() as $step) {
            if ($this->data($step) === null) {
                return $step;
            }
        }

        return 'done';
    }

    /** Whether the person may open this step now. A step this product does not have never opens. */
    public function canVisit(string $step): bool
    {
        return in_array($step, self::steps(), true) && self::number($step) <= self::number($this->firstIncomplete());
    }

    /**
     * The database password saved for the same server, database and user as
     * these details, or an empty string. This lets someone come back to the
     * database step, or test the connection, and leave the password box empty.
     *
     * @param  array<string, mixed>  $target  driver, host, port, database and username
     */
    public function savedDatabasePassword(array $target): string
    {
        foreach ([$this->draft('database'), $this->data('database')] as $saved) {
            if (! is_array($saved) || ! is_string($saved['secret'] ?? null) || ! self::sameServer($saved, $target)) {
                continue;
            }

            return self::unseal($saved['secret']) ?? '';
        }

        return '';
    }

    /** Forget everything the wizard stored. */
    public function forget(): void
    {
        $this->session->forget(self::KEY);
    }

    /** Encrypt a secret for the session. */
    public static function seal(#[\SensitiveParameter] string $secret): string
    {
        return Crypt::encryptString($secret);
    }

    /** Decrypt a secret from the session, or null if it cannot be read. */
    public static function unseal(string $sealed): ?string
    {
        try {
            return Crypt::decryptString($sealed);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private static function sameServer(array $a, array $b): bool
    {
        foreach (['driver', 'host', 'port', 'database', 'username'] as $field) {
            if (($a[$field] ?? null) !== ($b[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
