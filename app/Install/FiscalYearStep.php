<?php

namespace App\Install;

use Anvil\Platform\Install\FinishesSetup;
use Anvil\Platform\Install\InstallException;
use Anvil\Platform\Install\SetupStep;
use App\Ledger\FiscalYear;
use InvalidArgumentException;

/**
 * Anvil Books' setup step: the month the fiscal year starts in (plan decision
 * F9). It is kept as "fiscal_year_start_month" in settings.json, a whole number
 * from 1 to 12, and the container's App\Ledger\FiscalYear is made from it
 * (AppServiceProvider). It may change until the first entry posts
 * (FiscalYear::startMayChange()); Settings > General changes it under that rule.
 * An install set up before this step existed has no such field and starts in
 * January.
 *
 * Its page and form are App\Http\Controllers\Install\FiscalYearController.
 */
final class FiscalYearStep implements FinishesSetup, SetupStep
{
    /** The months: number => name. */
    public const MONTHS = [
        1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
        5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
        9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
    ];

    /** Why a change of the first month is refused (the mockups' sentence, then what happened). */
    public const REFUSED = 'The fiscal year\'s first month is fixed once anything is posted, and this ledger has posted entries, so it was not changed.';

    /** The settings.json field. */
    public const FIELD = 'fiscal_year_start_month';

    public function name(): string
    {
        return 'fiscal-year';
    }

    public function welcomePhrase(): string
    {
        return 'set when your fiscal year starts';
    }

    public function settingsKey(): string
    {
        return self::FIELD;
    }

    public function settingsValue(array $answers): mixed
    {
        return (int) $answers['month'];
    }

    public function checkSetting(mixed $value): mixed
    {
        if (! is_int($value) || $value < 1 || $value > 12) {
            throw new InvalidArgumentException('The setting "fiscal_year_start_month" must be a whole number from 1 to 12.');
        }

        return $value;
    }

    public function reviewView(): string
    {
        return 'install.review.fiscal-year';
    }

    public function finishingNote(): ?string
    {
        return null;
    }

    /**
     * As setup finishes: a database that already holds posted entries was
     * counted from January, so any other month is refused there.
     */
    public function finishSetup(mixed $value): void
    {
        if ($value !== 1 && ! FiscalYear::startMayChange()) {
            throw new InstallException(self::REFUSED);
        }
    }
}
