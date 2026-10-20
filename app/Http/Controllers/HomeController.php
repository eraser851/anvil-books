<?php

namespace App\Http\Controllers;

use Anvil\Platform\SettingsStore;
use Illuminate\Contracts\View\View;

/**
 * The first page after signing in.
 */
class HomeController extends Controller
{
    public function __invoke(SettingsStore $settings): View
    {
        return view('home', ['business' => $settings->business()]);
    }
}
