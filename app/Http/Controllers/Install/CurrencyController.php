<?php

namespace App\Http\Controllers\Install;

use Anvil\Platform\Install\Wizard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Install\CurrencyRequest;
use App\Install\CurrencyStep;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Books' setup step at /install/currency: the one currency of the books (see
 * CurrencyStep). Like every step of the shared wizard, it keeps its answer in
 * the wizard's session and goes on to the next step; the routes keep it in
 * order (install.step:currency).
 */
class CurrencyController extends Controller
{
    public function show(Request $request): View
    {
        $saved = Wizard::for($request)->data('currency') ?? [];

        $choices = [];

        foreach (array_keys(CurrencyStep::CHOICES) as $code) {
            $choices[$code] = CurrencyStep::label($code);
        }

        return view('install.currency', [
            'choices' => $choices,
            'selected' => (string) old('currency', $saved['currency'] ?? 'USD'),
        ]);
    }

    public function store(CurrencyRequest $request): RedirectResponse
    {
        Wizard::for($request)->remember('currency', ['currency' => $request->validated('currency')]);

        return redirect()->route(Wizard::route(Wizard::next('currency')));
    }
}
