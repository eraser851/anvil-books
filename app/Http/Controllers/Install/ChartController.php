<?php

namespace App\Http\Controllers\Install;

use Anvil\Platform\Install\Wizard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Install\ChartRequest;
use App\Install\ChartStep;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Books' own setup step at /install/chart: how to start the chart of accounts
 * (see ChartStep). Like every step of the shared wizard, it keeps its answers in
 * the wizard's session and goes on to the next step; the routes keep it in order
 * (install.step:chart).
 */
class ChartController extends Controller
{
    public function show(Request $request): View
    {
        $saved = Wizard::for($request)->data('chart') ?? [];

        return view('install.chart', [
            'choices' => ChartStep::CHOICES,
            'selected' => (string) old('chart', $saved['choice'] ?? 'template'),
        ]);
    }

    public function store(ChartRequest $request): RedirectResponse
    {
        Wizard::for($request)->remember('chart', ['choice' => $request->validated('chart')]);

        return redirect()->route(Wizard::route(Wizard::next('chart')));
    }
}
