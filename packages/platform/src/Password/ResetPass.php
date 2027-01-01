<?php

namespace Anvil\Platform\Password;

use Anvil\Core\Clock;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\Install\SetupOpenFile;
use Anvil\Platform\StorageException;
use Anvil\Platform\Support\OneTimeFile;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The one-time pass that lets the desktop app's own window choose a new password.
 *
 * The menu item "reset my password" runs the launcher, which runs
 * "php artisan anvil:password:reset --launcher". The command makes a pass here:
 *
 *  - a random secret of 32 bytes, written into password-reset.html in the data folder, a
 *    small page that only the person who runs the app can read (see ResetPassPage);
 *  - in the password_reset_tokens table, only the secret's SHA-256 and the time. There is
 *    one row for an account, so a new pass replaces the one before. An export and a backup
 *    leave the table out.
 *
 * The launcher opens that file in the app's window, and the page sends the secret to the
 * app, in the body of a form. So whoever can open the pass has read the file, and that
 * takes the computer account the app runs in: the app itself never reads the file for
 * anyone. Another person signed in to the same computer can ask the app for anything and
 * gets the one page that says it cannot be used.
 *
 * A secret opens once (spend()): in the same statement that finds it, the row gets another
 * digest, which nothing but the session of the browser that was first holds. From then on
 * the secret is worth nothing, the file is deleted, and the page works in that browser
 * until 15 minutes after the pass was made. Setting the password deletes the row, in the
 * same transaction, so a pass sets a password once.
 *
 * What it does not do is tell two programs of the same person apart: another program that
 * runs as the same person can read the file first. It could read the books' file anyway.
 */
final class ResetPass
{
    public const FILE = 'password-reset.html';

    /** How long a pass works, in seconds from when it was made. */
    public const SECONDS = 900;

    private const TABLE = 'password_reset_tokens';

    private const SESSION = 'anvil_password_reset';

    private const NOT_SAVED = 'password.pass_not_saved';

    public static function path(): string
    {
        return DataDirectory::path(self::FILE);
    }

    /**
     * A new pass for this account, in place of any it had.
     *
     * @throws StorageException it could not be saved, or the app's own port is not known; no pass was made, and no file is left
     */
    public static function make(User $user): void
    {
        $secret = bin2hex(random_bytes(32));
        $email = (string) $user->getAttribute('email');

        try {
            $address = self::address();
            QuietSave::run(self::NOT_SAVED, (int) $user->getAuthIdentifier(), static fn (): bool => DB::table(self::TABLE)->updateOrInsert(['email' => $email], [
                'token' => self::digest($secret),
                'created_at' => Clock::utc()->format('Y-m-d H:i:s'),
            ]));
        } catch (Throwable $exception) {
            self::removeFile();

            throw $exception;
        }

        try {
            OneTimeFile::put(self::path(), ResetPassPage::html($secret, $address));
        } catch (Throwable $exception) {
            self::removeFile();
            self::forget($email);

            throw $exception;
        }
    }

    /** Whether this is the secret of a pass that could be opened now. Changes nothing. */
    public static function isGood(Request $request, #[\SensitiveParameter] mixed $secret): bool
    {
        return self::find($request, $secret) !== null;
    }

    /**
     * Open the pass with its secret: what the session of this browser must hold from now on
     * (see hold()), or null, whatever the reason, and then nothing was changed. Of several
     * requests with the same secret, at the same moment or later, only one gets it.
     *
     * @return array{user: int, pass: string}|null
     */
    public static function spend(Request $request, #[\SensitiveParameter] mixed $secret): ?array
    {
        $found = self::find($request, $secret);

        if ($found === null) {
            return null;
        }

        $right = self::digest(bin2hex(random_bytes(32)));

        $first = self::quietly(static fn (): bool => DB::table(self::TABLE)
            ->where('email', $found['email'])
            ->where('token', $found['digest'])
            ->update(['token' => $right]) === 1);

        if ($first !== true) {
            return null;
        }

        // The secret in it opens nothing any more, so a file that cannot be deleted does no harm.
        self::removeFile();

        return ['user' => $found['user'], 'pass' => $right];
    }

    /** @param  array{user: int, pass: string}  $right  what spend() gave */
    public static function hold(Session $session, #[\SensitiveParameter] array $right): void
    {
        $session->put(self::SESSION, $right);
    }

    /**
     * Who this browser may choose a new password for, and until when; or null, whatever the
     * reason.
     *
     * @return array{user: User, until: CarbonImmutable}|null
     */
    public static function current(Request $request): ?array
    {
        return self::mayAsk($request) ? self::held($request->session()) : null;
    }

    /**
     * Use the pass this browser holds, inside the transaction that sets the password: true
     * for one request only, and only while the pass is good. The row is read with a lock, so
     * of two requests at the same moment the second waits, and then finds no row.
     */
    public static function useUp(Request $request): bool
    {
        if (! self::mayAsk($request)) {
            return false;
        }

        $held = self::held($request->session(), lock: true);

        return $held !== null && DB::table(self::TABLE)
            ->where('email', (string) $held['user']->getAttribute('email'))
            ->where('token', $request->session()->get(self::SESSION)['pass'])
            ->delete() === 1;
    }

    /** Remove an account's pass, used or not. */
    public static function forget(string $email): void
    {
        DB::table(self::TABLE)->where('email', $email)->delete();
    }

    /** Remove the local page, whatever is in it. */
    public static function removeFile(): void
    {
        OneTimeFile::remove(self::path());
    }

    /**
     * Where the local page sends the pass: this app on this computer, as its launcher set it. Never what a request says.
     *
     * @throws StorageException without a port the pass would go to whatever answers on port 80
     */
    private static function address(): string
    {
        $port = parse_url((string) config('app.url'), PHP_URL_PORT);

        if (! is_int($port) || $port < 1) {
            throw new StorageException('The address of the app (APP_URL) has no port, so the page that resets the password would not reach it.');
        }

        return 'http://127.0.0.1:'.$port.route('password.reset.open', absolute: false);
    }

    /** @return array{email: string, digest: string, user: int}|null */
    private static function find(Request $request, #[\SensitiveParameter] mixed $secret): ?array
    {
        if (! SetupOpenFile::isFromThisComputer($request) || ! is_string($secret) || preg_match('/^[0-9a-f]{64}$/D', $secret) !== 1) {
            return null;
        }

        $digest = self::digest($secret);
        $row = self::quietly(static fn (): ?object => DB::table(self::TABLE)->where('token', $digest)->first());

        if ($row === null || self::until($row) === null) {
            return null;
        }

        $user = Accounts::withEmail((string) $row->email);

        return $user === null ? null : ['email' => (string) $row->email, 'digest' => $digest, 'user' => (int) $user->getAuthIdentifier()];
    }

    /** When the database fails here the answer is the same page as for any other reason, and the log says so. */
    private static function quietly(Closure $ask): mixed
    {
        try {
            return QuietSave::run(self::NOT_SAVED, null, $ask);
        } catch (StorageException) {
            return null;
        }
    }

    /** This computer, straight to the app: the pass is for the desktop app's own window. */
    private static function mayAsk(Request $request): bool
    {
        return $request->hasSession() && SetupOpenFile::isFromThisComputer($request);
    }

    /** @return array{user: User, until: CarbonImmutable}|null */
    private static function held(Session $session, bool $lock = false): ?array
    {
        $held = $session->get(self::SESSION);

        if (! is_array($held) || ! is_int($held['user'] ?? null) || ! is_string($held['pass'] ?? null)) {
            return null;
        }

        $user = Accounts::find($held['user']);

        if ($user === null) {
            return null;
        }

        $row = DB::table(self::TABLE)
            ->where('email', (string) $user->getAttribute('email'))
            ->when($lock, static fn ($query) => $query->lockForUpdate())
            ->first();

        if ($row === null || ! hash_equals((string) $row->token, $held['pass'])) {
            return null;
        }

        $until = self::until($row);

        return $until === null ? null : ['user' => $user, 'until' => $until];
    }

    /** Until when this row's pass is good; null when it is not. */
    private static function until(object $row): ?CarbonImmutable
    {
        if ($row->created_at === null) {
            return null;
        }

        $made = CarbonImmutable::parse((string) $row->created_at, 'UTC');
        $age = Clock::utc()->getTimestamp() - $made->getTimestamp();

        // A few seconds of slack for a clock that was set back; a pass from later than that is not believed.
        return $age >= -5 && $age <= self::SECONDS ? $made->addSeconds(self::SECONDS) : null;
    }

    private static function digest(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }
}
