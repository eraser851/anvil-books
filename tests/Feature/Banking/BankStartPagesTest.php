<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Http\Sales\Settling;
use App\Models\BankAccount;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\BankStartRemoval;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * The Bank page and an account's bank start through their pages (BankController,
 * BankStartsController, FileNumberController; mockups/books-0.9, "Bank" and
 * "Bank start"). The rules are BankStartsTest's; here is what a person sees.
 */
class BankStartPagesTest extends TestCase
{
    use RunsOnEngines;
    use SendsBankForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    private function formAt(string $code = '1010'): string
    {
        return route('bank.starts.store', $this->accountId($code));
    }

    public function test_the_bank_page_before_any_account_is_started_and_after(): void
    {
        $page = (string) $this->get(route('bank'))->assertOk()->assertSee('No account is started yet')->assertDontSee('Import a file')->getContent();
        $this->assertStrictMarkup($page, 'bank, none started');
        $rows = $this->tableRows($page, 'none started');
        $this->assertSame(['1010 Checking', 'Not started'], array_slice($rows[0], 0, 2));
        $this->assertStringEndsWith(' owed', $rows[count($rows) - 1][2], 'a card\'s balance is what is owed');
        // The four tabs, in the mockups' order.
        preg_match('~<nav class="subnav bank-tabs".*?</nav>~s', $page, $tabs);
        $this->assertSame('Accounts Deposits Imports Rules', trim((string) preg_replace('/\s+/', ' ', strip_tags($tabs[0]))));

        $this->giveStart($this->startForm());
        $this->bankLines([['2027-05-03', -85000, 'CHECK 1205', '1205'], ['2027-05-04', -750, 'PARKING']]);
        $rows = $this->tableRows((string) $this->get(route('bank'))->assertOk()->getContent(), 'their lines to match');
        $this->assertSame('2 to match', $rows[0][1]);
        $this->assertSame('Not yetStarted Apr 30, 2027, the bank start of 1010 Checking', $rows[0][3]);
        $this->assertSame('Not started', $rows[1][1]);
        $this->assertSame('Match, 1010 Checking', $rows[0][4]);
    }

    public function test_when_every_account_is_matched_and_reconciled_to_one_day_the_page_says_so(): void
    {
        DB::table('ledger_accounts')->whereIn('subtype', ['bank', 'credit_card'])->where('code', '<>', '1010')->update(['retired_at' => now()]);
        $this->giveStart($this->startForm());
        $this->bankLines([['2027-05-03', -85000, 'CHECK 1205', '1205']]);
        $this->finishStatement('1010', '2027-05-08');
        $page = (string) $this->get(route('bank'))->assertOk()->getContent();
        $this->assertPageSays($page, 'Every bank line is matched. The account is reconciled through May 8, 2027.');
        $this->assertSame(['None', 'May 8, 2027'], [$this->tableRows($page, 'their lines')[0][1], $this->tableRows($page, 'their lines')[0][3]]);
    }

    public function test_a_start_with_outstanding_items_through_its_form(): void
    {
        $april = $this->moneyLine('2027-04-28', -85000);
        $march = $this->moneyLine('2027-03-12', -2500);
        $this->travelTo('2027-05-10 12:00:00');
        $page = (string) $this->get(route('bank.starts.create', $this->accountId('1010')))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'start form');
        $fields = $this->formFields($page);
        $this->assertSame('2027-04-30', $fields['date'], 'the end of last month');
        $this->assertPageSays($page, 'It posts nothing.', 'April 30, 2027', 'the opening balances among them');
        $this->assertStringContainsString('value="'.$april->id.'"', $page);
        $this->assertStringNotContainsString('name="out[]" value="'.$march->id.'"', $page, 'the newest month alone');

        // The months before, and an old item added: every button keeps what was typed.
        $fields = ['bank' => '12.34', 'out' => [(string) $april->id]] + $fields;
        $page = (string) $this->post($this->formAt(), $fields + ['action' => 'months'])->assertOk()->getContent();
        $this->assertStringContainsString('name="out[]" value="'.$march->id.'"', $page);
        $kept = $this->formFields($page);
        $this->assertSame(['12.34', [(string) $april->id]], [$kept['bank'], $kept['out']]);
        $page = (string) $this->post($this->formAt(), $kept + ['action' => 'add'])->assertOk()->assertSee('Remove old item 1')->getContent();
        $this->assertStringContainsString('autofocus', $page);
        $books = $this->booksOn('1010', '2027-04-30');
        $form = ['out' => [(string) $april->id, (string) $march->id], 'old' => [['date' => '2025-12-22', 'number' => '988', 'amount' => '-40.00']], 'bank' => self::typedCents($books + 85000 + 2500 + 4000)] + $this->formFields($page);
        $this->post($this->formAt(), $form + ['action' => 'sums'])->assertOk()->assertSee('The two agree.');
        $this->assertSame(0, BankStart::query()->count());

        $sent = $this->post($this->formAt(), $form + ['action' => 'start']);
        $start = BankStart::query()->sole();
        $sent->assertRedirect(route('bank.starts.show', $start));
        $this->assertEqualsCanonicalizing([-85000, -2500, -4000], BankStartItem::query()->pluck('amount_minor')->map(intval(...))->all());
        $shown = (string) $this->get(route('bank.starts.show', $start))->assertOk()->getContent();
        $this->assertStrictMarkup($shown, 'bank start');
        $this->assertPageSays($shown, '1010 Checking is started. Nothing was posted.', 'April 30, 2027', 'Take the start off', 'cannot be reversed or voided, the opening balances among them');
        $this->assertCount(3, $this->tableRows($shown, 'What the bank had not shown yet'));

        // Twice, and the form of an account that has a start.
        $this->followRedirects($this->post($this->formAt(), $form + ['action' => 'start']))->assertSee('This form was sent already.');
        $this->assertSame(1, BankStart::query()->count());
        $this->get(route('bank.starts.create', $this->accountId('1010')))->assertRedirect(route('bank.starts.show', $start));
    }

    public function test_an_old_item_is_taken_away_by_its_number(): void
    {
        $old = [['date' => '2025-12-01', 'number' => '1', 'amount' => '-1.00'], ['date' => '2025-12-02', 'number' => '2', 'amount' => '-2.00']];
        $page = (string) $this->post($this->formAt(), ['date' => '2027-04-30', 'old' => $old, 'action' => 'remove-1'])->assertOk()->getContent();
        $this->assertSame([$old[1]], $this->formFields($page)['old']);
    }

    public function test_each_refusal_is_on_its_field_and_changes_nothing(): void
    {
        $books = $this->booksOn('1010', '2027-04-30');
        $base = ['key' => md5('refused'), 'date' => '2027-04-30', 'bank' => self::typedCents($books)];
        $before = $this->digestOfTheBank();
        $wasNot = ["1010 Checking wasn't started."];
        $cents = static fn (int $minor): string => Settling::plain($minor);

        $form = ['bank' => self::typedCents($books - 1)] + $base;
        $this->assertRefused($this->post($this->formAt(), $form + ['action' => 'start']), ['s-bank' => "The bank's balance is \$0.01 less than it comes to: {$cents($books)} in the books and nothing outstanding. Look for a balance read a day early or late, or a check or deposit not ticked."], [...$wasNot, "This is \$0.01 less than the books and the outstanding items come to, {$cents($books)}.", 'The two are $0.01 apart.'], $form, 'a cent off');

        $form = ['date' => '2027-06-01'] + $base;
        $this->assertStringContainsString('id="s-date-error"', (string) $this->post($this->formAt(), $form + ['action' => 'start'])->assertStatus(422)->getContent());
        $form = ['bank' => 'about ten'] + $base;
        $this->assertStringContainsString('id="s-bank-error"', (string) $this->post($this->formAt(), $form + ['action' => 'start'])->assertStatus(422)->assertSee('about ten')->getContent());
        $form = ['bank' => ''] + $base;
        $this->assertRefused($this->post($this->formAt(), $form + ['action' => 'start']), ['s-bank' => "Give the bank's balance on the start date, as an amount."], $wasNot, $form, 'no balance');
        $form = ['old' => [['date' => '', 'number' => '988', 'amount' => '-40.00'], ['date' => '2027-04-02', 'number' => '', 'amount' => 'x']]] + $base;
        $html = (string) $this->post($this->formAt(), $form + ['action' => 'start'])->assertStatus(422)->getContent();
        $this->assertStringContainsString('id="o1-date-error"', $html);
        $this->assertStringContainsString('id="o2-date-error"', $html);
        $this->assertStringContainsString('id="o2-amount-error"', $html);
        $this->assertSame(1, substr_count($html, 'id="o2-amount-error"'));
        $this->post($this->formAt(), ['out' => ['999999']] + $base + ['action' => 'start'])->assertStatus(422)->assertSee('Look at the list again');
        $this->post($this->formAt(), [])->assertStatus(200);
        $this->post($this->formAt('6030'), $base + ['action' => 'start'])->assertNotFound();
        $this->get(route('bank.starts.create', $this->accountId('6030')))->assertNotFound();
        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_a_cards_balance_is_typed_as_what_is_owed(): void
    {
        $books = $this->booksOn('2010', '2027-04-30');
        $page = (string) $this->get(route('bank.starts.create', $this->accountId('2010')))->assertOk()->assertSee('What the card was owed on that date')->getContent();
        $this->post($this->formAt('2010'), ['bank' => self::typedCents(-$books), 'date' => '2027-04-30', 'action' => 'start'] + $this->formFields($page))->assertRedirect();
        $this->assertSame($books, BankStart::query()->sole()->bank_minor);
        $this->get(route('bank.starts.show', 1))->assertSee(' owed');
    }

    public function test_a_start_is_taken_off_after_its_question_and_not_while_something_is_matched(): void
    {
        $start = $this->giveStart($this->startForm());
        [$line] = $this->bankLines([['2027-05-03', -85000, 'CHECK 1205', '1205']]);
        $entries = DB::table('ledger_entries')->count();
        $match = $this->matchRow($line);
        $before = $this->digestOfTheBank();
        $address = route('bank.starts.take-off', $start);
        $this->get(route('bank.starts.show', $start))->assertOk()->assertSee('The start cannot be taken off now.');
        $this->get($address)->assertOk()->assertSee('The start cannot be taken off now.')->assertDontSee('Take the start off</button>', false);
        $this->post($address, ['step' => 'confirm', 'reason' => 'Wrong date'])->assertStatus(422)->assertSee('The start cannot be taken off now.');
        $this->assertSame($before, $this->digestOfTheBank());

        DB::table('bank_match_removals')->insert(['bank_match_id' => $match, 'removed_at' => now(), 'removed_by' => 1]);
        $page = (string) $this->get($address)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'take off the start');
        $this->assertPageSays($page, 'Take the bank start off 1010 Checking?', 'Lines already brought in stay');
        $this->post($address, ['step' => 'confirm', 'reason' => str_repeat('x', 201)])->assertStatus(422)->assertSee('id="q-reason-error"', false);
        $this->assertSame(0, BankStartRemoval::query()->count());
        $this->post($address, ['step' => 'confirm', 'reason' => 'Wrong date'])->assertRedirect(route('bank.starts.show', $start));
        $this->get(route('bank.starts.show', $start))->assertOk()->assertSee('The bank start is taken off.')->assertSee('Wrong date')->assertDontSee('Take the start off');
        $this->followRedirects($this->post($address, ['step' => 'confirm', 'reason' => 'Again']))->assertSee('The bank start was taken off already.');
        $this->assertSame(['Wrong date'], BankStartRemoval::query()->pluck('reason')->all());
        $this->get($address)->assertRedirect(route('bank.starts.show', $start));
        $this->assertSame($entries, DB::table('ledger_entries')->count());
        // Its lines wait for another start, and the account's pages lead back to Bank.
        $this->get(route('bank.account', $this->accountId('1010')))->assertRedirect(route('bank'));
    }

    public function test_the_number_a_file_named_is_forgotten_after_its_question(): void
    {
        $start = $this->giveStart($this->startForm());
        $account = $this->accountId('1010');
        $address = route('bank.file-number', $account);
        $this->get($address)->assertRedirect(route('bank.account', $account));
        $this->importFile('1010', $this->ofxFile($this->ofxStatement([['2027-05-03', -85000, 'CHECK', 'A1']])));
        $this->get(route('bank.starts.show', $start))->assertSee('An account ending 4410')->assertSee($address, false);
        $page = (string) $this->get($address)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'forget the number');
        $this->assertPageSays($page, 'Forget the file\'s account number?', 'for the account ending 4410', 'Lines already brought in stay.');
        $before = $this->digestOfTheBank();
        $this->post($address, ['step' => 'edit'])->assertRedirect(route('bank.account', $account));
        $this->assertSame($before, $this->digestOfTheBank());
        $this->followRedirects($this->post($address, ['step' => 'confirm']))->assertOk()->assertSee('account number is forgotten');
        $this->assertNull(BankAccount::query()->where('account_id', $account)->sole()->file_key);
        $this->post($address, ['step' => 'confirm'])->assertRedirect();
        // With the start off the number can still be there: the form for the next start says so.
        $waiting = app(BankImports::class)->offer($account, 'x.ofx', $this->ofxFile($this->ofxStatement([['2027-05-04', -100, 'X', 'A2']])));
        app(BankImports::class)->confirmAccount($waiting->id);
        $this->post(route('bank.starts.take-off', $start), ['step' => 'confirm'])->assertRedirect();
        $this->get(route('bank.starts.create', $account))->assertSee($address, false);
    }
}
