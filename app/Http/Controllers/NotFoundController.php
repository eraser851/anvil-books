<?php

namespace App\Http\Controllers;

/**
 * Answers an address that no route matches with the usual "page not found".
 *
 * It exists so unmatched addresses pass through the "web" middleware like every
 * other page: before setup has finished they go to /install (see InstallGuard),
 * and afterwards they get the 404 page as before.
 */
class NotFoundController extends Controller
{
    public function __invoke(): never
    {
        abort(404);
    }
}
