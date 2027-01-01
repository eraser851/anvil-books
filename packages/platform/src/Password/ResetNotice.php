<?php

namespace Anvil\Platform\Password;

use Anvil\Core\Clock;
use Anvil\Platform\AtomicFile;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;
use Illuminate\Http\Request;

/**
 * What Home says once, at the first sign-in after a reset: that the password was reset,
 * when and how, so that someone who did not do it finds out.
 *
 * It is a small file in the data folder, one for each person, so it outlives a restart
 * and a cleared cache. An export and a backup hold the database and not this file, so it
 * never travels with them. It names the password it is about by a keyed digest of the
 * hash, so it says nothing once that is not the person's password any more: when the
 * reset did not go through after all, or when a backup was restored over the install.
 *
 * It holds no secret. It can be read by others where the data folder lets them, because
 * on a server the command may be run by another user than the web server's.
 */
final class ResetNotice
{
    /** The file is tiny. A larger one is not ours. */
    private const MAX_BYTES = 1024;

    public static function path(int|string $userId): string
    {
        return DataDirectory::path('password-reset-notice-'.(int) $userId.'.json');
    }

    /** @throws StorageException */
    public static function write(int $userId, #[\SensitiveParameter] string $passwordHash, string $how): void
    {
        self::save($userId, ['at' => Clock::utc()->format('Y-m-d\TH:i:s\Z'), 'how' => $how], $passwordHash);
    }

    /**
     * The person changed the password again before seeing it: it still has something to say.
     *
     * @throws StorageException
     */
    public static function carryOver(int $userId, #[\SensitiveParameter] string $oldHash, #[\SensitiveParameter] string $newHash): void
    {
        $notice = self::read($userId, $oldHash);

        if ($notice !== null) {
            self::save($userId, $notice, $newHash);
        }
    }

    /**
     * The notice for the person who opened this page, once: the file is deleted by asking,
     * and only the request that deletes it gets the words. Null when there is none, and for
     * a request that shows no page (HEAD), which must not use it up.
     */
    public static function take(Request $request): ?string
    {
        $user = $request->user();

        if ($user === null || ! $request->isMethod('GET')) {
            return null;
        }

        $userId = (int) $user->getAuthIdentifier();
        $path = self::path($userId);

        clearstatcache(true, $path);

        if (is_link($path) || ! is_file($path)) {
            return null;
        }

        $notice = self::read($userId, (string) $user->getAuthPassword());

        return @unlink($path) && $notice !== null ? self::words($notice['at'], $notice['how']) : null;
    }

    /** When and how, as the notice says it: "March 29, 2028 at 9:14 AM, on this computer, from the menu". */
    public static function words(string $at, string $how): string
    {
        return Clock::shown($at, 'F j, Y \a\t g:i A').', '.match ($how) {
            SetPassword::FROM_THE_MENU => 'on this computer, from the menu',
            SetPassword::ON_THE_SERVER => 'by a command on the server',
            default => 'by a command on this computer',
        };
    }

    /** @return array{at: string, how: string}|null */
    private static function read(int $userId, #[\SensitiveParameter] string $passwordHash): ?array
    {
        $path = self::path($userId);

        clearstatcache(true, $path);

        if (is_link($path) || ! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return null;
        }

        $held = json_decode((string) @file_get_contents($path), true);

        if (! is_array($held)
            || ! is_string($held['password'] ?? null) || ! hash_equals(self::digest($passwordHash), $held['password'])
            || ! is_string($held['at'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $held['at']) !== 1
            || ! in_array($held['how'] ?? null, SetPassword::HOW, true)) {
            return null;
        }

        return ['at' => $held['at'], 'how' => $held['how']];
    }

    /**
     * @param  array{at: string, how: string}  $notice
     *
     * @throws StorageException
     */
    private static function save(int $userId, array $notice, #[\SensitiveParameter] string $passwordHash): void
    {
        AtomicFile::write(self::path($userId), json_encode([...$notice, 'password' => self::digest($passwordHash)], JSON_THROW_ON_ERROR), 0644);
    }

    private static function digest(#[\SensitiveParameter] string $passwordHash): string
    {
        return hash_hmac('sha256', 'reset-notice|'.$passwordHash, (string) config('app.key'));
    }
}
