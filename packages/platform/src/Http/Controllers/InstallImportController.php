<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Platform\Http\Requests\Install\ImportRequest;
use Anvil\Platform\Install\ImportInstall;
use Anvil\Platform\Install\InstallException;
use Anvil\Platform\Install\Wizard;
use Anvil\Platform\InstallState;
use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The setup wizard's import page at /install/import: bring in an export made by
 * another install of the same version instead of creating a new owner.
 *
 * It is a side road of the wizard, not a step: the routes keep it closed until
 * the setup code has been entered and the database step is done (the same
 * rule as the owner step), limit how often it can be used, and close it with
 * the rest of the wizard once setup has finished (see InstallGuard), so a
 * finished install can never be overwritten from the browser. Importing also
 * refuses a database that already has data.
 *
 * No setup code, password or database detail is ever shown or logged.
 */
class InstallImportController
{
    public function show(): View
    {
        return view('anvil-platform::install.import', [
            'available' => ExportFormat::isAvailable(),
            'uploadLimit' => (string) ini_get('upload_max_filesize'),
        ]);
    }

    public function store(ImportRequest $request, ImportInstall $import, InstallState $state): RedirectResponse
    {
        // The guard that runs first already sends a finished install away; this keeps
        // the rule in the one place that would do the damage as well.
        if ($state->isInstalled()) {
            return redirect()->route('login');
        }

        $wizard = Wizard::for($request);

        // A big export takes longer than a web request is usually allowed.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        try {
            $import($wizard, (string) $request->file('export')?->getRealPath());
        } catch (InstallException|TransferException|StorageException $exception) {
            // All three carry a plain sentence that is safe to show.
            return redirect()->route('install.import')->withErrors(['export' => $exception->getMessage()]);
        }

        // Setup is finished: forget what was collected, and end this session so
        // nothing from it is left behind, as when setup finishes the usual way.
        $wizard->forget();
        $request->session()->invalidate();

        return redirect()->route('login');
    }
}
