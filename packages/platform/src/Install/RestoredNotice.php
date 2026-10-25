<?php

namespace Anvil\Platform\Install;

use Anvil\Core\Product;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The message the sign-in page shows once, right after a restore on the setup
 * pages: that the product's data ("your books") was restored, from which backup, and what became of the
 * key (kept, not kept, or none to keep).
 *
 * It travels in a short-lived cookie and not in the session, on purpose. The setup
 * pages keep their session in files (Anvil\Platform\Http\Middleware\InstallGuard swaps the
 * "database" session driver for "file" until setup has finished, because the
 * tables may not exist yet), and the installed application uses the configured
 * driver again. A message flashed into the session of the last setup request is
 * written to a file the next request, which is an installed request that reads
 * the database, never looks at. Browsers and test sessions that keep everything in
 * one place do not show this; a real install does.
 *
 * The cookie holds a code, never a sentence: the time the backup was made (checked
 * against a strict pattern) and one of three words. The sentence is built here
 * from fixed text, so nothing a visitor sends is ever shown. It is encrypted like
 * every cookie of the application, is gone after 15 minutes, and is deleted by the
 * sign-in page when it has been shown.
 */
final class RestoredNotice
{
    public const COOKIE = 'anvil_restored';

    /** The key file given for the restore was kept as this install's backup key. */
    public const KEPT = 'kept';

    /** It was asked for, and could not be done after the restore. */
    public const FAILED = 'failed';

    /** Nothing was asked for: the install has no backup key yet. */
    public const NONE = 'none';

    private const MINUTES = 15;

    /** The cookie to send with the redirect to the sign-in page. */
    public static function cookie(string $madeAt, string $key): Cookie
    {
        return cookie(self::COOKIE, $madeAt.'|'.$key, self::MINUTES);
    }

    /** The cookie that takes it away again. */
    public static function forget(): Cookie
    {
        return cookie()->forget(self::COOKIE);
    }

    /** The sentence to show, or null when there is no notice or the cookie is not one of ours. */
    public static function read(Request $request): ?string
    {
        $value = $request->cookie(self::COOKIE);

        // The time is exactly the form a backup's header holds it in (BackupHeader checks it the same way).
        if (! is_string($value) || preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)\|(kept|failed|none)$/D', $value, $match) !== 1) {
            return null;
        }

        return self::sentence($match[1], $match[2]);
    }

    public static function sentence(string $madeAt, string $key): string
    {
        $restored = 'Your '.Product::word('data').' were restored from the backup made on '.$madeAt.'. Sign in with an account from the install it came from.';

        return match ($key) {
            self::KEPT => $restored.' The key file you uploaded was kept as this install\'s backup key, so new backups are sealed with it. Keep your own copy of it somewhere other than this computer; Settings > Backups reminds you until you say a copy is saved.',
            self::FAILED => $restored.' The key file could not be kept (the application log says why). This install has no backup key yet: after signing in, make one in Settings > Backups.',
            default => $restored.' This install has no backup key yet: after signing in, make one in Settings > Backups.',
        };
    }
}
