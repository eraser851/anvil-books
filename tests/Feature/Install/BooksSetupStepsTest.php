<?php

namespace Tests\Feature\Install;

use Anvil\Platform\InstallState;
use App\Install\CurrencyStep;
use App\Install\FiscalYearStep;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Ledger\StarterChart;
use App\Models\LedgerAccount;
use App\Models\User;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Books' setup steps after the business (setup is seven steps): the currency
 * (step 4), the fiscal year's first month (step 5) and the chart of accounts
 * (step 6), which is started as setup finishes.
 */
class BooksSetupStepsTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    private function toTheCurrencyStep(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->post(route('install.business.store'), $this->businessAnswers())->assertRedirect(route('install.currency'));
    }

    /** @return array<string, mixed> */
    private function savedSettings(): array
    {
        return json_decode((string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'), true, 8, JSON_THROW_ON_ERROR);
    }

    public function test_the_currency_step_offers_the_mockups_currencies_in_their_words(): void
    {
        $this->toTheCurrencyStep();

        $html = $this->get(route('install.currency'))
            ->assertOk()
            ->assertSee('Step 4 of 7')
            ->assertSee('Anvil Books keeps the whole ledger in one currency. Which one are your books in?')
            ->assertSee("It can't be changed after setup, and Anvil Books never converts between currencies.", false)
            ->assertSee('<option value="USD" selected>US dollar (USD, $)</option>', false)
            ->assertSeeInOrder(['US dollar (USD, $)', 'Canadian dollar (CAD, $)', 'Euro (EUR, €)', 'British pound (GBP, £)', 'Australian dollar (AUD, $)', 'New Zealand dollar (NZD, $)', 'Mexican peso (MXN, $)', 'Indian rupee (INR, ₹)', 'Japanese yen (JPY, ¥)'])
            ->getContent();

        $this->assertStrictMarkup($html, 'currency step');
        $this->assertStringContainsString(route('install.business'), $html, 'Back goes to the business');
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function badCurrencies(): array
    {
        return [
            'nothing at all' => [[]],
            'empty' => [['currency' => '']],
            'not offered' => [['currency' => 'CHF']],
            'lower case' => [['currency' => 'usd']],
            'a list' => [['currency' => ['USD']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    #[DataProvider('badCurrencies')]
    public function test_the_currency_step_refuses_a_currency_not_on_the_list(array $answers): void
    {
        $this->toTheCurrencyStep();

        $this->post(route('install.currency.store'), $answers)
            ->assertRedirect(route('install.currency'))
            ->assertSessionHasErrors('currency');

        $this->assertNull(session('install.steps.currency'));
        $this->get(route('install.fiscal-year'))->assertRedirect(route('install.currency'));
    }

    public function test_the_fiscal_year_step_asks_the_first_month_in_the_mockups_words(): void
    {
        $this->toTheCurrencyStep();
        $this->post(route('install.currency.store'), ['currency' => 'EUR'])->assertRedirect(route('install.fiscal-year'));

        $html = $this->get(route('install.fiscal-year'))
            ->assertOk()
            ->assertSee('Step 5 of 7')
            ->assertSee('Most small businesses use the calendar year.')
            ->assertSee('The fiscal year starts on the first day of')
            ->assertSee('January means January 1 to December 31. It can be changed until the first entry is posted.')
            ->assertSee('<option value="1" selected>January</option>', false)
            ->assertSee('<option value="12" >December</option>', false)
            ->getContent();

        $this->assertStrictMarkup($html, 'fiscal-year step');
        $this->assertStringContainsString(route('install.currency'), $html, 'Back goes to the currency');
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function badMonths(): array
    {
        return [
            'nothing at all' => [[]],
            'zero' => [['fiscal_year_start_month' => '0']],
            'thirteen' => [['fiscal_year_start_month' => '13']],
            'a name' => [['fiscal_year_start_month' => 'April']],
            'a list' => [['fiscal_year_start_month' => ['4']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    #[DataProvider('badMonths')]
    public function test_the_fiscal_year_step_refuses_a_month_that_is_not_one_of_twelve(array $answers): void
    {
        $this->toTheCurrencyStep();
        $this->post(route('install.currency.store'), $this->currencyAnswers());

        $this->post(route('install.fiscal-year.store'), $answers)
            ->assertRedirect(route('install.fiscal-year'))
            ->assertSessionHasErrors('fiscal_year_start_month');

        $this->assertNull(session('install.steps.fiscal-year'));
        $this->get(route('install.chart'))->assertRedirect(route('install.fiscal-year'));
    }

    public function test_the_answers_are_on_the_review_page_and_saved_when_setup_finishes(): void
    {
        $this->toTheCurrencyStep();
        $this->post(route('install.currency.store'), ['currency' => 'GBP'])->assertRedirect(route('install.fiscal-year'));
        $this->post(route('install.fiscal-year.store'), ['fiscal_year_start_month' => '4'])->assertRedirect(route('install.chart'));
        $this->post(route('install.chart.store'), ['chart' => 'empty'])->assertRedirect(route('install.done'));

        $this->get(route('install.done'))
            ->assertOk()
            ->assertSee('Step 7 of 7')
            ->assertSeeInOrder(['Currency', 'British pound (GBP, £)', 'Fiscal year starts', 'April', 'Chart of accounts', 'Start empty']);

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $settings = $this->savedSettings();
        $this->assertSame('GBP', $settings['currency']);
        $this->assertSame(4, $settings['fiscal_year_start_month']);
        $this->assertSame('empty', $settings['chart_of_accounts']);

        // The empty chart: only the two accounts the books need.
        $this->assertSame(StarterChart::EMPTY, LedgerAccount::query()->orderBy('code')->pluck('code')->map(static fn (mixed $code): string => (string) $code)->all());
    }

    public function test_a_database_that_already_has_a_chart_stops_setup_and_nothing_is_kept(): void
    {
        $this->completeEverySetupStep();
        app(StarterChart::class)->start('empty');

        $this->post(route('install.finish'))
            ->assertRedirect(route('install.done'))
            ->assertSessionHasErrors(['finish' => 'This database already has a chart of accounts, so setup did not start another one and nothing was kept. Use an empty database.']);

        $this->assertSame(0, User::query()->count());
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json');
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertSame(2, LedgerAccount::query()->count(), 'the chart that was there is left as it was');
    }

    public function test_a_database_with_posted_entries_keeps_january_and_refuses_another_month(): void
    {
        // A database that already holds a posted entry (counted from January).
        app(StarterChart::class)->start('template');
        $rent = LedgerAccount::query()->where('code', '6010')->value('id');
        $checking = LedgerAccount::query()->where('code', '1010')->value('id');
        app(Posting::class)->post(new EntryInput(new Source('journal_draft', 1, 'posted'), '2026-01-02', 'Rent', 'journal', [
            new LineInput((int) $rent, 85000),
            new LineInput((int) $checking, -85000),
        ]));

        $this->toTheCurrencyStep();
        $this->post(route('install.currency.store'), $this->currencyAnswers());
        $this->post(route('install.fiscal-year.store'), ['fiscal_year_start_month' => '4']);
        $this->post(route('install.chart.store'), ['chart' => 'import-later']);

        $this->post(route('install.finish'))
            ->assertRedirect(route('install.done'))
            ->assertSessionHasErrors(['finish' => FiscalYearStep::REFUSED]);

        $this->assertSame(0, User::query()->count());
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json');
    }

    public function test_each_step_checks_its_own_setting(): void
    {
        $this->assertSame('JPY', (new CurrencyStep)->checkSetting('JPY'));
        $this->assertSame(12, (new FiscalYearStep)->checkSetting(12));

        foreach ([[new CurrencyStep, 'CHF', 'The setting "currency" must be one of: USD, CAD, EUR, GBP, AUD, NZD, MXN, INR, JPY.'], [new FiscalYearStep, '4', 'The setting "fiscal_year_start_month" must be a whole number from 1 to 12.'], [new FiscalYearStep, 0, 'The setting "fiscal_year_start_month" must be a whole number from 1 to 12.']] as [$step, $value, $message]) {
            try {
                $step->checkSetting($value);
                $this->fail('A wrong value was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }
}
