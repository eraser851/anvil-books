<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

/**
 * The design page: every interface component in the current theme.
 * The route exists only when config('anvil.design_page') is true.
 */
class DesignController extends Controller
{
    public function __invoke(): View
    {
        return view('design');
    }
}
