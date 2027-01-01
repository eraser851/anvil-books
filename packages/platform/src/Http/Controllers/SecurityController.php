<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Platform\SettingsStore;
use Anvil\Platform\StorageException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Settings > Security. The page is for everyone signed in, who change their own
 * password there (see Anvil\Platform\Http\Controllers\Auth\PasswordController).
 * Its other part, and saving it, is for the owner only (the "manage-security" gate):
 * the app lock (see Anvil\Platform\Lock\AppLock). Off, or 5, 15
 * or 60 minutes without use. It is one setting for everyone who uses the
 * install, kept as "lock_minutes" in settings.json in the data folder; each
 * person unlocks with their own password.
 */
class SecurityController
{
    /** The choices on the page, as the form sends them. */
    private const CHOICES = ['off', '5', '15', '60'];

    public function __construct(private readonly SettingsStore $settings) {}

    public function edit(): View
    {
        $saved = $this->settings->lockMinutes();
        $typed = old('lock');

        return view('anvil-platform::settings.security', [
            'chosen' => is_string($typed) && in_array($typed, self::CHOICES, true) ? $typed : ($saved === null ? 'off' : (string) $saved),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $choice = $request->validate(
            ['lock' => ['required', 'string', Rule::in(self::CHOICES)]],
            ['lock.required' => 'Choose when to lock.', 'lock.in' => 'Choose Off, 5 minutes, 15 minutes or 60 minutes.'],
        )['lock'];

        $minutes = $choice === 'off' ? null : (int) $choice;

        try {
            $this->settings->updateLockMinutes($minutes);
        } catch (StorageException|InvalidArgumentException) {
            return redirect()
                ->route('security.edit')
                ->withInput()
                ->withErrors(['lock' => 'The setting could not be saved. The settings file in the data folder cannot be read or written, so it was left as it is.']);
        }

        return redirect()->route('security.edit')->with('status', $minutes === null
            ? 'Saved: the lock is off.'
            : 'Saved: lock after '.$minutes.' minutes without use.');
    }
}
