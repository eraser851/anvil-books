<?php

namespace Anvil\Platform\Password;

/**
 * The small local page the desktop app's menu item "reset my password" opens: a file in
 * the data folder that only the person who runs the app can read, and that sends the
 * one-time pass to the app (see ResetPass).
 *
 * It is opened as a file, so nothing of the app's own pages reaches it: it has its own few
 * lines of style, in the browser's light or dark colors, and asks for nothing from
 * anywhere. Its script presses the button; without scripts, the person does.
 */
final class ResetPassPage
{
    /** The name of the field that carries the pass. */
    public const FIELD = 'pass';

    private const SCRIPT = 'document.forms[0].submit();';

    /** @param  string  $address  where the app listens, like http://127.0.0.1:PORT, with the path that opens the pass */
    public static function html(#[\SensitiveParameter] string $secret, string $address): string
    {
        $name = e((string) config('anvil.name'));
        $action = e($address);
        $pass = e($secret);
        $field = self::FIELD;
        $script = self::SCRIPT;
        $digest = base64_encode(hash('sha256', $script, true));
        $site = e((string) preg_replace('~^(https?://[^/]+).*$~s', '$1', $address));

        return <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-{$digest}'; form-action {$site}; base-uri 'none'">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="color-scheme" content="light dark">
        <meta name="referrer" content="no-referrer">
        <title>{$name}: reset my password</title>
        <style>
        body { margin: 0; padding: 2rem 1rem; background: Canvas; color: CanvasText; font: 1rem/1.5 system-ui, sans-serif; }
        main { max-width: 32rem; margin: 0 auto; }
        h1 { font-size: 1.5rem; line-height: 1.25; }
        button { min-height: 2.75rem; padding: 0 1rem; font: inherit; }
        </style>
        </head>
        <body>
        <main>
        <h1>Reset my password</h1>
        <p>The page where you choose a new password for {$name} opens by itself. If it does not, use the button.</p>
        <form method="post" action="{$action}">
        <input type="hidden" name="{$field}" value="{$pass}">
        <button type="submit">Choose a new password</button>
        </form>
        </main>
        <script>{$script}</script>
        </body>
        </html>

        HTML;
    }
}
