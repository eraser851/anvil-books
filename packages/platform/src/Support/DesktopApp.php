<?php

namespace Anvil\Platform\Support;

/**
 * Whether this is the desktop app or an install on a server.
 *
 * The desktop app's launchers (Windows and Linux) name the program folder in the
 * environment, as ANVIL_INSTALL_DIR, for the web server and for every command they
 * run. Nothing sets it on a server or in a container, so without it this is a
 * server: what only the desktop app may do stays closed.
 */
final class DesktopApp
{
    public static function isThis(): bool
    {
        $folder = config('anvil.update.install_dir');

        return is_string($folder) && $folder !== '';
    }
}
