<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Core\Clock;
use Anvil\Platform\Http\Requests\Settings\GeneralRequest;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\StorageException;
use Anvil\Platform\Support\TimeZoneList;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * Settings > General, for the owner only (the "manage-general" gate, applied in
 * the routes): the install's time zone. It is one setting for everyone who uses
 * the install, kept as "timezone" in settings.json in the data folder, and it
 * decides what "today" and "this month" mean and the clock times are shown on
 * (see Anvil\Core\Clock). Nothing that is already saved changes with it.
 */
class GeneralController
{
    public function __construct(private readonly SettingsStore $settings) {}

    /** The settings page. */
    public function edit(): View
    {
        $inUse = Clock::zone();
        $typed = old('timezone', $inUse);

        return view('anvil-platform::settings.general', [
            'zones' => TimeZoneList::groups(),
            // What was chosen before a refused save, when it is on the list; or else what is in use.
            'timezone' => is_string($typed) && Clock::isZone($typed) ? $typed : $inUse,
            // The time there now, as plain text: a wrong choice is seen at once. It does not tick.
            'now' => Clock::now()->format('g:i A \o\n l, F j, Y'),
        ]);
    }

    /** Save the time zone, changing nothing else in settings.json. */
    public function update(GeneralRequest $request): RedirectResponse
    {
        $zone = (string) $request->validated('timezone');

        try {
            $this->settings->updateTimezone($zone);
        } catch (StorageException|InvalidArgumentException) {
            // Neither message names a value, but one of them can name a field of
            // the file, so a plain sentence is shown instead.
            return redirect()
                ->route('general.edit')
                ->withInput()
                ->withErrors(['timezone' => 'The time zone could not be saved. The settings file in the data folder cannot be read or written, so it was left as it is.']);
        }

        return redirect()->route('general.edit')->with('status', 'Time zone saved: '.TimeZoneList::label($zone).'.');
    }
}
