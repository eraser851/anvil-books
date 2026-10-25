<?php

namespace App\Http\Controllers;

use Anvil\Platform\Backup\KeyCopy;
use Anvil\Platform\SettingsStore;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

/**
 * The first page after signing in.
 *
 * The owner (and no one else) is reminded here about backups until they are
 * set up: no backup key yet, or a key file whose copy has not been confirmed
 * (see Anvil\Platform\Backup\KeyCopy). The desktop app has no terminal, so this is where a
 * desktop owner is told.
 */
class HomeController extends Controller
{
    public function __invoke(SettingsStore $settings, KeyCopy $copy): View
    {
        return view('home', [
            'business' => $settings->business(),
            'backupReminder' => Gate::allows('manage-backups') ? $copy->reminder() : null,
        ]);
    }
}
