<?php

namespace App\Support;

use Anvil\Core\Currency;
use Anvil\Platform\SettingsStore;
use App\Install\CurrencyStep;
use App\Install\FiscalYearStep;
use App\Ledger\FiscalYear;
use Illuminate\Database\QueryException;

/**
 * The books' own settings, as setup saved them in settings.json: the currency
 * (CurrencyStep) and the fiscal year's first month (FiscalYearStep).
 *
 * An install set up before those steps existed has neither field, and nothing
 * is written to it: it reads as US dollars and a fiscal year from January, as
 * the plan says (F6, F9), and it does not go through setup again. A field that
 * is there but not usable (edited by hand) reads the same way; the next save
 * through Settings > General or an import checks the whole file and refuses it.
 *
 * The file is read on each call: it is small, and a cached answer would outlive
 * a restore or an import in the same process.
 */
final class BooksSettings
{
    public function __construct(private readonly SettingsStore $settings = new SettingsStore) {}

    /** The three-letter code of the books' currency. */
    public function currency(): string
    {
        $code = $this->settings->read()['currency'] ?? null;

        return is_string($code) && array_key_exists($code, CurrencyStep::CHOICES) ? $code : Currency::DEFAULT_CODE;
    }

    /** Whether setup saved a currency (false for an install set up before it asked). */
    public function currencyChosen(): bool
    {
        $code = $this->settings->read()['currency'] ?? null;

        return is_string($code) && array_key_exists($code, CurrencyStep::CHOICES);
    }

    /**
     * Whether the fiscal year's first month may still change: only until the first
     * entry posts (FiscalYear::startMayChange()). When the ledger cannot be read, the
     * answer is no: a change that cannot be checked is not made.
     */
    public function fiscalYearMayChange(): bool
    {
        try {
            return FiscalYear::startMayChange();
        } catch (QueryException) {
            return false;
        }
    }

    /** The month the fiscal year starts in, 1 to 12. */
    public function fiscalYearStartMonth(): int
    {
        $month = $this->settings->read()[FiscalYearStep::FIELD] ?? null;

        return is_int($month) && $month >= 1 && $month <= 12 ? $month : 1;
    }
}
