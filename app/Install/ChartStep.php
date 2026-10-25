<?php

namespace App\Install;

use Anvil\Platform\Install\SetupStep;
use InvalidArgumentException;

/**
 * Anvil Books' own setup step: how to start the chart of accounts. Only the
 * choice is kept, as "chart_of_accounts" in settings.json; no chart is built yet.
 * Its page and form are App\Http\Controllers\Install\ChartController.
 */
final class ChartStep implements SetupStep
{
    /** The choices, and how each is described. */
    public const CHOICES = [
        'template' => [
            'label' => 'Start from a standard chart',
            'help' => 'A ready-made list of accounts for a small service business, which you can change.',
        ],
        'empty' => [
            'label' => 'Start empty',
            'help' => 'No accounts at first. You add each one yourself.',
        ],
        'import-later' => [
            'label' => 'Import my own chart later',
            'help' => 'Skip this for now and bring in a chart from a file after setup.',
        ],
    ];

    public function name(): string
    {
        return 'chart';
    }

    public function welcomePhrase(): string
    {
        return 'pick how to start your chart of accounts';
    }

    public function settingsKey(): string
    {
        return 'chart_of_accounts';
    }

    public function settingsValue(array $answers): mixed
    {
        return $answers['choice'];
    }

    public function checkSetting(mixed $value): mixed
    {
        if (! in_array($value, array_keys(self::CHOICES), true)) {
            throw new InvalidArgumentException('The setting "chart_of_accounts" must be one of: '.implode(', ', array_keys(self::CHOICES)).'.');
        }

        return $value;
    }

    public function reviewView(): string
    {
        return 'install.review.chart';
    }

    public function finishingNote(): ?string
    {
        return 'The chart of accounts will be created in a later version.';
    }
}
