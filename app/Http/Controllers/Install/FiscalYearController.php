<?php

namespace App\Http\Controllers\Install;

use Anvil\Platform\Install\Wizard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Install\FiscalYearRequest;
use App\Install\FiscalYearStep;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Books' setup step at /install/fiscal-year: the month the fiscal year starts
 * in (see FiscalYearStep). Like every step of the shared wizard, it keeps its
 * answer in the wizard's session and goes on to the next step; the routes keep
 * it in order (install.step:fiscal-year). The rule that the month is fixed once
 * an entry posts is checked as setup finishes (FiscalYearStep::finishSetup()):
 * until then there is no database to ask.
 */
class FiscalYearController extends Controller
{
    public function show(Request $request): View
    {
        $saved = Wizard::for($request)->data('fiscal-year') ?? [];

        return view('install.fiscal-year', [
            'months' => FiscalYearStep::MONTHS,
            'selected' => (int) old('fiscal_year_start_month', $saved['month'] ?? 1),
        ]);
    }

    public function store(FiscalYearRequest $request): RedirectResponse
    {
        Wizard::for($request)->remember('fiscal-year', ['month' => (int) $request->validated('fiscal_year_start_month')]);

        return redirect()->route(Wizard::route(Wizard::next('fiscal-year')));
    }
}
