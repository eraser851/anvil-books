<?php

namespace App\Install;

use Anvil\Platform\Install\FinishesSetup;
use Anvil\Platform\Install\InstallException;
use Anvil\Platform\Install\SetupStep;
use App\Ledger\Refused;
use App\Ledger\StarterChart;
use InvalidArgumentException;

/**
 * Anvil Books' own setup step: how to start the chart of accounts. The choice
 * is kept as "chart_of_accounts" in settings.json, and when setup finishes the
 * chart is started from it (App\Ledger\StarterChart::start(), in the same
 * transaction that creates the owner; see FinishesSetup): the standard chart,
 * the two accounts the books need, or nothing yet for a chart imported from a
 * CSV file after setup. The keys stay as they were saved before this step
 * built anything ("template", "empty", "import-later"); only the words changed,
 * to the approved mockup's.
 *
 * Its page and form are App\Http\Controllers\Install\ChartController.
 */
final class ChartStep implements FinishesSetup, SetupStep
{
    /** The choices, and how each is described. */
    public const CHOICES = [
        'template' => [
            'label' => 'Start from a standard chart',
            'help' => 'A ready-made list of accounts for a small service business, which you can change.',
        ],
        'empty' => [
            'label' => 'Start empty',
            'help' => 'Only the two accounts the books need: retained earnings and opening balance equity. You add the rest.',
        ],
        'import-later' => [
            'label' => 'Import my own chart',
            'help' => 'Bring in a chart from a CSV file right after setup.',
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
        return null;
    }

    /** Start the chart chosen, as setup finishes. A database that already holds a different chart stops setup. */
    public function finishSetup(mixed $value): void
    {
        try {
            app(StarterChart::class)->start((string) $value);
        } catch (Refused) {
            throw new InstallException('This database already has a chart of accounts, so setup did not start another one and nothing was kept. Use an empty database.');
        }
    }
}
