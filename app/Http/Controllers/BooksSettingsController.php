<?php

namespace App\Http\Controllers;

use Anvil\Platform\SettingsStore;
use Anvil\Platform\StorageException;
use App\Install\FiscalYearStep;
use App\Support\BooksSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * The books' part of Settings > General (resources/views/settings/books-general),
 * for the owner only: the fiscal year's first month, which may change until the
 * first entry posts (F9; App\Ledger\FiscalYear::startMayChange()) and is refused after,
 * with the mockups' sentence. The currency has no form: it is chosen at setup
 * and never changes (F6). Its errors go in the "books" bag, apart from the time
 * zone's.
 */
class BooksSettingsController extends Controller
{
    public function update(Request $request, SettingsStore $settings, BooksSettings $books): RedirectResponse
    {
        $validator = validator($request->all(), [
            'fiscal_year_start_month' => ['required', 'string', Rule::in(array_map('strval', array_keys(FiscalYearStep::MONTHS)))],
        ], [
            'fiscal_year_start_month.required' => 'Choose the month your fiscal year starts in.',
            'fiscal_year_start_month.string' => 'Choose one of the twelve months.',
            'fiscal_year_start_month.in' => 'Choose one of the twelve months.',
        ]);

        if ($validator->fails()) {
            return redirect()->route('general.edit')->withInput()->withErrors($validator, 'books');
        }

        if (! $books->fiscalYearMayChange()) {
            return redirect()->route('general.edit')->withErrors(['fiscal_year_start_month' => FiscalYearStep::REFUSED], 'books');
        }

        $month = (int) $validator->validated()['fiscal_year_start_month'];

        try {
            $settings->updateProductField(FiscalYearStep::FIELD, $month);
        } catch (StorageException|InvalidArgumentException) {
            return redirect()
                ->route('general.edit')
                ->withInput()
                ->withErrors(['fiscal_year_start_month' => 'The fiscal year could not be saved. The settings file in the data folder cannot be read or written, so it was left as it is.'], 'books');
        }

        return redirect()->route('general.edit')->with('books-status', 'Fiscal year saved: it starts in '.FiscalYearStep::MONTHS[$month].'.');
    }
}
