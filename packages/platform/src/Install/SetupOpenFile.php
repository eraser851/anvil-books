<?php

namespace Anvil\Platform\Install;

use Anvil\Platform\DataDirectory;
use Anvil\Platform\SetupCode;
use Illuminate\Http\Request;

/**
 * How the desktop app opens setup without anyone typing the setup code.
 *
 * Just before it opens the window, the desktop app's launcher copies the setup
 * code into a second file, `setup-open.txt` in the data folder, which only the
 * person who runs the app can read. It then opens `/install`, with nothing in
 * the address. The welcome page asks this class, which opens setup when all of
 * these hold:
 *
 *  - the request comes from this computer: its network address is a loopback
 *    one (127.x.x.x or ::1), it asks for this computer by a loopback name
 *    (127.0.0.1, localhost or [::1]), and it did not pass through a proxy (no
 *    "Forwarded", "X-Forwarded-For", "X-Real-IP" or "Via" header). The network
 *    address is the one the web server saw, never one a header claims;
 *  - the file is there, is at most SECONDS old, and holds the setup code.
 *
 * The file is deleted as soon as it is read, whether it opened setup or not,
 * so it works once: the window the launcher opens uses it up. A request from
 * anywhere else never reads it and never uses it up.
 *
 * This replaces the address the launchers used to open,
 * `/install/unlock?code=...`: an address stays in the browser's history, and on
 * Linux it was part of the browser's command line, which every program on the
 * computer can read. The code is now only ever in files that only its owner can
 * read, and in the form on the welcome page when a person types it.
 *
 * What this does not do: tell apart two people signed in to the same computer
 * at the same moment. In the seconds between the launcher writing the file and
 * its window loading the page, another program on the same computer that asks
 * for `/install` first would be let in instead (and the window would then ask
 * for the code, which is how it would be noticed). Reading the code itself
 * still needs the data folder.
 */
final class SetupOpenFile
{
    public const FILE = 'setup-open.txt';

    /** How long after the launcher wrote the file it still opens setup. */
    public const SECONDS = 120;

    /** The file holds one short line. A larger one is not ours. */
    private const MAX_BYTES = 256;

    private const PROXY_HEADERS = ['Forwarded', 'X-Forwarded-For', 'X-Forwarded-Host', 'X-Real-IP', 'Via'];

    private const LOOPBACK_NAMES = ['127.0.0.1', 'localhost', '[::1]', '::1'];

    public static function path(): string
    {
        return DataDirectory::path(self::FILE);
    }

    /**
     * Whether this request may open setup with the launcher's file. When it is
     * from this computer, the file is used up by asking.
     */
    public function opens(Request $request, SetupCode $code): bool
    {
        if (! self::isFromThisComputer($request)) {
            return false;
        }

        $held = $this->take();

        return $held !== null && $code->matches($held);
    }

    /** Delete the file. Setup calls this when it finishes (see SetupCode::forget()). */
    public static function remove(): void
    {
        $path = self::path();

        clearstatcache(true, $path);

        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }

    /** Whether the request came from this computer, straight to the app. */
    public static function isFromThisComputer(Request $request): bool
    {
        foreach (self::PROXY_HEADERS as $header) {
            if ($request->headers->has($header)) {
                return false;
            }
        }

        // The address the web server saw. Request::ip() can be one a trusted proxy's header names.
        $address = (string) $request->server->get('REMOTE_ADDR');
        $packed = @inet_pton($address);

        if ($packed === false) {
            return false;
        }

        $loopback = strlen($packed) === 4
            ? $packed[0] === "\x7f"
            : $packed === inet_pton('::1') || $packed === inet_pton('::ffff:127.0.0.1');

        if (! $loopback) {
            return false;
        }

        $host = strtolower((string) $request->headers->get('Host'));
        $name = str_starts_with($host, '[')
            ? substr($host, 0, (int) strpos($host, ']') + 1)
            : explode(':', $host, 2)[0];

        return in_array($name, self::LOOPBACK_NAMES, true);
    }

    /**
     * What the file holds, or null when there is no usable file. The file is
     * deleted either way: it is for one use.
     */
    private function take(): ?string
    {
        $path = self::path();

        clearstatcache(true, $path);

        if (is_link($path) || ! is_file($path)) {
            return null;
        }

        $age = time() - (int) @filemtime($path);
        $size = (int) @filesize($path);
        $text = $size >= 1 && $size <= self::MAX_BYTES ? @file_get_contents($path) : false;

        @unlink($path);

        // A little slack for a clock that was set back while the app was starting.
        if ($text === false || $age > self::SECONDS || $age < -5) {
            return null;
        }

        return $text;
    }
}
