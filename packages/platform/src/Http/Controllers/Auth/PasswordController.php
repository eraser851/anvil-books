<?php

namespace Anvil\Platform\Http\Controllers\Auth;

use Anvil\Platform\Lock\AppLock;
use Anvil\Platform\Password\PasswordRule;
use Anvil\Platform\Password\SetPassword;
use Anvil\Platform\StorageException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Settings > Security, "Your password": whoever is signed in changes their own, and
 * nobody else's. The account is the session's; the form names none.
 *
 * Everything wrong with the form is said at once, and no password is ever put back into
 * it. A wrong current password counts as one on the lock page does, with the same counter
 * (see Anvil\Platform\Lock\AppLock): the fifth in 15 minutes signs the person out.
 */
class PasswordController
{
    /** Flashed for the page after a change. */
    public const CHANGED_FLASH = 'anvil_password_changed';

    /** The error bag with the summary's words, which are shorter than the field's. */
    public const SUMMARY_BAG = 'password_summary';

    public function update(Request $request, AppLock $lock, SetPassword $set): RedirectResponse
    {
        $user = $request->user();
        $hash = (string) $user->getAuthPassword();
        $current = $request->input('current_password');
        $new = $request->input('password');
        $summary = PasswordRule::problems($new, $request->input('password_confirmation'));
        $fields = $summary;

        if (! is_string($current) || $current === '' || strlen($current) > 256) {
            $summary = ['current_password' => 'Type your current password.'] + $summary;
            $fields = $summary;
        } elseif (! ($try = $lock->tryPassword($user, static fn (): bool => self::isRight($current, $hash)))->right) {
            if ($try->signsOut()) {
                $lock->signOut($request);
                Log::warning('Five wrong passwords in Settings > Security signed someone out.', ['event' => 'password.signed_out', 'user' => $user->getAuthIdentifier()]);

                return redirect()->route('login')->with(AppLock::SIGNED_OUT_FLASH, 'security');
            }

            Log::info('A wrong current password was typed in Settings > Security.', ['event' => 'password.wrong_current', 'user' => $user->getAuthIdentifier(), 'tries' => $try->count]);

            $wrong = 'That is not your current password.';
            $summary = ['current_password' => $wrong] + $summary;
            $fields = ['current_password' => sprintf('%s %d of %d tries used in the last %d minutes. Five wrong ones sign you out.', $wrong, $try->count, AppLock::MAX_WRONG, AppLock::WRONG_MINUTES)] + $fields;
        }

        if ($summary !== []) {
            return self::refused($summary, $fields);
        }

        try {
            $changed = $set->change($user, $hash, $new, $request->session());
        } catch (StorageException $exception) {
            if ($exception->mayBeSaved()) {
                // If it was saved, this session ends at its next page, and these words with it.
                Auth::guard('web')->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->with(SetPassword::UNSURE_FLASH, true);
            }

            return self::refused($problem = ['save' => 'It could not be saved. Check that this site may write to the data folder, then try again.'], $problem);
        }

        // Another browser changed it in this same moment: what was typed here is not the current one any more.
        return $changed
            ? redirect()->route('security.edit')->with(self::CHANGED_FLASH, true)
            : self::refused($problem = ['current_password' => 'That is not your current password.'], $problem);
    }

    /**
     * @param  array<string, string>  $summary
     * @param  array<string, string>  $fields
     */
    private static function refused(array $summary, array $fields): RedirectResponse
    {
        return redirect()->route('security.edit')->withErrors($fields)->withErrors($summary, self::SUMMARY_BAG);
    }

    /** A stored hash that is not one this application makes (or is empty) matches no password. */
    private static function isRight(#[\SensitiveParameter] string $password, string $hash): bool
    {
        try {
            return $hash !== '' && Hash::check($password, $hash);
        } catch (RuntimeException) {
            return false;
        }
    }
}
