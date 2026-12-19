<?php

namespace Tests\Feature;

use Anvil\Core\Currency;
use Anvil\Platform\SettingsStore;
use App\Install\FiscalYearStep;
use App\Ledger\EntryInput;
use App\Ledger\FiscalYear;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Ledger\StarterChart;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Support\BooksSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Settings > General, the books' part: the currency is shown and never changes
 * (F6); the fiscal year's first month changes until the first entry posts, and
 * is refused after (F9). An install set up before setup asked either question
 * reads as US dollars and January, and nothing is written to it.
 */
class BooksGeneralSettingsTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('A long enough password')]);
        }

        $this->owner = User::query()->findOrFail(1);
        $this->other = User::query()->findOrFail(2);

        app(SettingsStore::class)->write([
            'database' => ['driver' => 'sqlite', 'file' => 'books.sqlite'],
            'business' => ['name' => 'Test Studio', 'address' => '1 Test Lane'],
            'currency' => 'CAD',
            'fiscal_year_start_month' => 1,
            'chart_of_accounts' => 'template',
        ]);

        $this->actingAs($this->owner);
    }

    private function postAnEntry(): void
    {
        app(StarterChart::class)->start('template');
        app(Posting::class)->post(new EntryInput(new Source('journal_draft', 1, 'posted'), '2026-01-02', 'Rent', 'journal', [
            new LineInput((int) LedgerAccount::query()->where('code', '6010')->value('id'), 85000),
            new LineInput((int) LedgerAccount::query()->where('code', '1010')->value('id'), -85000),
        ]));
    }

    public function test_the_page_shows_the_currency_and_offers_the_month_while_nothing_is_posted(): void
    {
        $html = $this->get('/settings/general')
            ->assertOk()
            ->assertSeeInOrder(['The books', 'Currency and fiscal year', 'Owner only'])
            ->assertSeeInOrder(['Currency', 'Canadian dollar (CAD, $)'])
            ->assertSee('The fiscal year starts on the first day of')
            ->assertSee('It can be changed until the first entry is posted.')
            ->assertSee('<option value="1" selected>January</option>', false)
            ->assertSee('Save the fiscal year')
            ->getContent();

        $this->assertStrictMarkup($html, 'Settings > General');
        $this->assertStringContainsString('action="'.route('general.books.update').'"', $html);
        $this->assertStringNotContainsString('name="currency"', $html, 'the currency is never a field');
    }

    public function test_the_owner_changes_the_month_and_nothing_else_changes(): void
    {
        $before = app(SettingsStore::class)->read();

        $this->post(route('general.books.update'), ['fiscal_year_start_month' => '7'])
            ->assertRedirect(route('general.edit'))
            ->assertSessionHas('books-status', 'Fiscal year saved: it starts in July.');

        $after = app(SettingsStore::class)->read();
        $this->assertSame(7, $after['fiscal_year_start_month']);
        unset($after['fiscal_year_start_month'], $before['fiscal_year_start_month']);
        $this->assertSame($before, $after);

        $this->assertSame(7, app(FiscalYear::class)->startMonth);
        $this->get('/settings/general')->assertSee('<option value="7" selected>July</option>', false);
    }

    public function test_a_month_that_is_not_one_of_twelve_is_refused(): void
    {
        foreach (['0', '13', 'July', ''] as $value) {
            $this->post(route('general.books.update'), ['fiscal_year_start_month' => $value])
                ->assertRedirect()
                ->assertSessionHasErrorsIn('books', 'fiscal_year_start_month');
        }

        $this->assertSame(1, app(SettingsStore::class)->read()['fiscal_year_start_month']);
    }

    public function test_once_an_entry_is_posted_the_month_is_shown_and_a_change_is_refused(): void
    {
        $this->postAnEntry();

        $this->get('/settings/general')
            ->assertOk()
            ->assertSeeInOrder(['Currency', 'Canadian dollar (CAD, $)', 'Fiscal year starts', 'January'])
            ->assertDontSee('Save the fiscal year')
            ->assertDontSee('name="fiscal_year_start_month"', false);

        $this->post(route('general.books.update'), ['fiscal_year_start_month' => '4'])
            ->assertRedirect()
            ->assertSessionHasErrorsIn('books', ['fiscal_year_start_month' => FiscalYearStep::REFUSED]);

        $this->assertSame(1, app(SettingsStore::class)->read()['fiscal_year_start_month']);
    }

    public function test_only_the_owner_may_change_the_month(): void
    {
        $this->actingAs($this->other);

        $this->post(route('general.books.update'), ['fiscal_year_start_month' => '4'])->assertForbidden();
        $this->assertSame(1, app(SettingsStore::class)->read()['fiscal_year_start_month']);
    }

    public function test_the_ledger_reads_the_saved_currency_and_month(): void
    {
        app(SettingsStore::class)->updateProductField('fiscal_year_start_month', 10);

        $this->assertSame('CAD', Currency::current()->code);
        $this->assertSame(10, app(FiscalYear::class)->startMonth);
    }

    public function test_an_install_set_up_before_these_questions_reads_as_us_dollars_and_january(): void
    {
        $settings = app(SettingsStore::class)->read();
        unset($settings['currency'], $settings['fiscal_year_start_month']);
        app(SettingsStore::class)->write($settings);
        $written = (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json');

        $books = new BooksSettings;
        $this->assertSame('USD', $books->currency());
        $this->assertFalse($books->currencyChosen());
        $this->assertSame(1, $books->fiscalYearStartMonth());
        $this->assertSame('USD', Currency::current()->code);
        $this->assertSame(1, app(FiscalYear::class)->startMonth);

        $this->get('/settings/general')->assertOk()->assertSee('US dollar (USD, $)');
        $this->get('/')->assertOk();

        $this->assertSame($written, (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'), 'reading writes nothing');
    }
}
