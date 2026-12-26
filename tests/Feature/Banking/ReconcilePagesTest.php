<?php

namespace Tests\Feature\Banking;

use App\Banking\BankStarts;
use App\Ledger\Lock;
use App\Models\Reconciliation;
use App\Models\ReconciliationUndo;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\FinishesStatements;
use Tests\Support\MakesDeposits;
use Tests\Support\SendsBankForms;
use Tests\Support\WatchesWrites;
use Tests\TestCase;

/**
 * Agreeing a statement through its pages (ReconcileController and
 * FinishedStatementsController; mockups/books-0.9, reconcile-*), on the small
 * books. The rules are ReconciliationsTest's and StatementReadingTest's; the
 * fixture's figures are read from the pages in LarkspurStatementPagesTest.
 */
class ReconcilePagesTest extends TestCase
{
    use FinishesStatements;
    use MakesDeposits;
    use RunsOnEngines;
    use SendsBankForms;
    use WatchesWrites;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    private function closing(string $date, int $more = 0): string
    {
        return self::typedCents($this->bankOn('1010', $date) + $more);
    }

    /** @param array<string, string> $query */
    private function address(array $query = [], string $code = '1010'): string
    {
        return route('bank.reconcile', [$this->accountId($code)] + $query);
    }

    public function test_an_account_with_no_start_has_no_statement_to_agree(): void
    {
        $this->get($this->address(code: '1020'))->assertRedirect(route('bank'));
        $this->post(route('bank.reconcile.store', $this->accountId('1020')), ['end' => '2027-05-01', 'closing' => '0.00', 'step' => 'confirm'])->assertRedirect(route('bank'));
        $this->assertSame(0, Reconciliation::query()->count());
    }

    public function test_the_forms_refusals_are_at_their_fields_and_it_keeps_what_was_typed(): void
    {
        $page = (string) $this->get($this->address())->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the form');
        $this->assertPageSays($page, 'After April 30, 2027, where the bank start is.', 'None yet. The first statement starts from April 30, 2027');
        $this->finishStatement('1010', '2027-05-02');

        foreach ([
            'no date' => [['end' => 'soon', 'closing' => '1.00'], ['q-end']],
            'no closing balance' => [['end' => '2027-05-05', 'closing' => ''], ['q-close']],
            'words for a balance' => [['end' => '2027-05-05', 'closing' => 'lots'], ['q-close']],
            'neither can be read' => [['end' => 'soon', 'closing' => 'lots'], ['q-end', 'q-close']],
            'on the last statement\'s day' => [['end' => '2027-05-02', 'closing' => '1.00'], ['q-end']],
            'after today' => [['end' => '2027-05-11', 'closing' => '1.00'], ['q-end']],
        ] as $what => [$typed, $fields]) {
            foreach (['GET', 'POST'] as $method) {
                $writes = $this->writesOf(function () use ($method, $typed, &$html): void {
                    $html = (string) $this->call($method, $this->address(), $typed + ($method === 'POST' ? ['step' => 'confirm'] : []))->assertStatus(422)->assertSee('This statement wasn\'t opened.')->getContent();
                });
                $this->assertSame([], array_values(array_diff($writes, $method === 'POST' ? ['begin'] : [])), $what);
                $this->assertStrictMarkup($html, $what);
                $this->assertStringContainsString('value="'.$typed['end'].'"', $html, $what);

                foreach (['q-end', 'q-close'] as $field) {
                    $this->assertSame(in_array($field, $fields, true), preg_match('~id="'.$field.'"[^>]*aria-invalid~', $html) === 1, "{$what}: {$field}");
                }
            }
        }

        $this->assertSame(1, Reconciliation::query()->count());
        $change = (string) $this->get($this->address(['end' => '2027-05-05', 'closing' => '12.00', 'change' => '1']))->assertOk()->getContent();
        $this->assertStringContainsString('value="12.00"', $change);
        $this->assertCount(1, $this->tableRows($change, 'Finished statements of 1010 Checking'));
    }

    public function test_the_working_page_says_what_is_left_and_what_to_look_for(): void
    {
        [$matched] = $this->bankLines([['2027-05-03', -4200, 'CHECK 1201'], ['2027-05-05', -750, 'QUARRY PARKING']]);
        $this->explained($matched);
        $this->moneyLine('2027-05-06', -9900);
        $writes = $this->writesOf(function () use (&$html): void {
            $html = (string) $this->get($this->address(['end' => '2027-05-07', 'closing' => $this->closing('2027-05-07', -300)]))->assertOk()->getContent();
        });
        $this->assertSame([], $writes, 'the working page writes nothing and locks nothing');
        $this->assertStrictMarkup($html, 'the working page');
        $this->assertPageSays($html, '1 is left to match', '1 bank line is left', 'A difference of $3.00: what to look for', 'Money out of 3.00 that is on the statement and was not brought in.', 'Money in of 3.00 that is on the statement once.', 'It cannot be finished yet.', 'The bank\'s lines not matched yet');
        $this->assertSame([['QUARRY PARKING', 'May 5, 2027', '−7.50']], $this->tableRows($html, 'Bank lines to match, up to May 7, 2027'));
        $this->assertSame([['Outstanding', '−99.00']], $this->tableRows($html, 'In the books, not on the bank', 'tfoot'));
        $this->assertStringNotContainsString('Finish this statement', $html);

        // Asked for all the same, it is refused where it stands, and nothing is written.
        foreach ([[], ['step' => 'confirm', 'key' => md5('too soon')]] as $send) {
            $refused = (string) $this->post($this->address(), ['end' => '2027-05-07', 'closing' => $this->closing('2027-05-07', -300)] + $send)->assertStatus(422)->assertSee('The statement wasn\'t finished.', false)->getContent();
            $this->assertStrictMarkup($refused, 'refused');
        }

        $this->assertSame(0, Reconciliation::query()->count());
        $right = (string) $this->get($this->address(['end' => '2027-05-07', 'closing' => $this->closing('2027-05-07')]))->assertOk()->getContent();
        $this->assertStringNotContainsString('what to look for', $right);
        $this->assertPageSays($right, 'It cannot be finished yet.');
    }

    public function test_the_files_own_balances_show_the_first_day_apart(): void
    {
        $start = $this->bankOn('1010', '2027-04-30');
        // The bank's balance after each day has a line this file left out: 5.00 out on the 5th.
        $rows = [['2027-05-03', -1000, 'ONE', $start - 1000], ['2027-05-06', -2000, 'TWO', $start - 3500]];
        $csv = "Date,Description,Amount,Balance\n".implode('', array_map(static fn (array $row): string => sprintf("%s,%s,%s,%s\n", $row[0], $row[2], self::typedCents($row[1]), self::typedCents($row[3])), $rows));
        $this->importThroughThePages('1010', $csv);
        $form = (string) $this->get($this->address())->assertOk()->getContent();
        $this->assertPageSays($form, 'The file\'s own balance, to compare:', 'It is not filled in for you.', 'From statement.csv.');
        $html = (string) $this->get($this->address(['end' => '2027-05-07', 'closing' => self::typedCents($start - 3500)]))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'apart');
        $this->assertPageSays($html, 'A difference of $5.00: what to look for', 'The first day apart');
        $this->assertMatchesRegularExpression('~<tr\s+class="first-off"\s*>\s*<td class="lead"><time datetime="2027-05-06">~', $html);
    }

    public function test_a_balance_taken_during_a_day_never_turns_the_days_to_look_at_around(): void
    {
        $start = $this->bankOn('1010', '2027-04-30');
        $file = static fn (array $rows): string => "Date,Description,Amount,Balance\n".implode('', array_map(static fn (array $row): string => sprintf("%s,%s,%s,%s\n", $row[0], $row[2], self::typedCents($row[1]), self::typedCents($row[3])), $rows));
        // The first file was taken on the 3rd before that day's second line; the second agrees on the 6th.
        $this->importThroughThePages('1010', $file([['2027-05-03', -1000, 'ONE', $start - 1000]]), 'first.csv');
        $this->importThroughThePages('1010', $file([['2027-05-03', -500, 'ONE B', $start - 1500], ['2027-05-06', -2000, 'TWO', $start - 3500]]), 'second.csv');

        $html = (string) $this->get($this->address(['end' => '2027-05-07', 'closing' => self::typedCents($start - 4000)]))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'partway');
        // The 3rd is the first day apart, and the 6th, which agrees, is after it: so no day agreed before it.
        $this->assertPageSays($html, 'A difference of $5.00: what to look for', 'They are apart on May 3, 2027.', 'See the lines of May 1, 2027 to May 3, 2027');
        $this->assertStringNotContainsString('They agree on', $html);
        $this->assertMatchesRegularExpression('~<tr\s+class="first-off"\s*>\s*<td class="lead"><time datetime="2027-05-03">~', $html);
    }

    public function test_a_statement_is_finished_once_after_its_question(): void
    {
        [$one, $two] = $this->bankLines([['2027-05-03', -4200, 'CHECK 1201'], ['2027-05-05', 1500, 'BRANCH DEPOSIT']]);
        $this->explained($one, $two);
        $this->moneyLine('2027-05-06', -9900);
        $statement = ['end' => '2027-05-07', 'closing' => $this->closing('2027-05-07')];
        $address = $this->address();
        $writes = $this->writesOf(function () use ($statement, $address, &$work, &$question): void {
            $work = (string) $this->get($this->address($statement))->assertOk()->assertSee('Finish this statement')->getContent();
            $question = (string) $this->post($address, $this->formFields($work, $address) + ['action' => 'finish'])->assertOk()->getContent();
        });
        $this->assertSame([], $writes, 'neither the working page nor the question writes or locks');
        $this->assertStrictMarkup($work, 'ready');
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($work, '2 of 2', 'Add back what is outstanding', 'The statement\'s closing balance');
        $this->assertPageSays($question, 'Finish the statement of May 7, 2027?', '2, all matched', '1, −99.00', 'Its 2 bank lines and their matches are locked', 'An entry can still be posted with a date by May 7, 2027 while the books are open there', 'It posts nothing and does not close the books.');
        $answer = $this->formFields($question, $address);
        $this->post($address, $answer + ['step' => 'edit'])->assertRedirect($this->address($statement));

        $page = (string) $this->followRedirects($this->post($address, $answer + ['step' => 'confirm']))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'the report');
        $finished = Reconciliation::query()->sole();
        $this->assertPageSays($page, 'The statement of May 7, 2027 is finished.', '1010 Checking is reconciled through May 7, 2027.', '1010 Checking, reconciled', 'On this statement: 2 bank lines');
        $this->assertStringContainsString(route('bank.statements.show', $finished), (string) $this->get(route('bank.account', $this->accountId('1010')))->getContent());
        $this->followRedirects($this->post($address, $answer + ['step' => 'confirm']))->assertOk()->assertSee('This form was sent already.');
        // A form of its own for the same statement is refused: it is behind the last one.
        $this->post($address, ['key' => md5('another')] + $answer + ['step' => 'confirm'])->assertStatus(422);
        $this->assertSame(1, Reconciliation::query()->count());
        $this->assertTheBooksHold();
    }

    public function test_what_is_recorded_since_is_beside_the_report_and_not_in_it(): void
    {
        $statement = $this->finishStatement('1010', '2027-05-05');
        $address = route('bank.statements.show', $statement);
        $report = static fn (string $html): string => (string) preg_replace('~^.*(<section class="panel statement".*?</section>).*$~s', '$1', $html);
        $before = $report((string) $this->get($address)->assertOk()->getContent());
        $csv = $this->get("{$address}?format=csv")->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $entry = $this->moneyLine('2027-05-04', -2500)->entry;
        $page = (string) $this->get($address)->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'recorded since');
        $this->assertSame($before, $report($page), 'the report says the same');
        $this->assertSame($csv, $this->get("{$address}?format=csv")->getContent());
        $this->assertSame([[$entry->number, 'May 4, 2027', 'May 10, 2027', 'For the bank start tests', '−25.00']], $this->tableRows($page, 'posted after the report'));

        // Everything after the report is left off when it prints.
        foreach (['rs-h', 'ru-h'] as $id) {
            $this->assertStringContainsString("<section class=\"panel no-print\" aria-labelledby=\"{$id}\">", $page);
        }
    }

    public function test_the_latest_is_undone_once_with_a_reason_and_an_earlier_one_is_not(): void
    {
        [$first, $second] = [$this->finishStatement('1010', '2027-05-03'), $this->finishStatement('1010', '2027-05-05')];
        $this->assertStringNotContainsString(route('bank.statements.undo', $first).'" class', $page = (string) $this->get(route('bank.statements.show', $first))->assertOk()->getContent());
        $this->assertStringNotContainsString('id="ru-h"', $page);
        $refused = (string) $this->get(route('bank.statements.undo', $first))->assertOk()->getContent();
        $this->assertStrictMarkup($refused, 'refused');
        $this->assertPageSays($refused, 'This statement cannot be undone now.', 'A later statement of this account is finished, to May 5, 2027.');
        $this->post(route('bank.statements.undo.store', $first), ['reason' => 'Wrong'])->assertStatus(422)->assertSee('This statement cannot be undone now.');

        $address = route('bank.statements.undo.store', $second);
        $writes = $this->writesOf(function () use ($second, &$question): void {
            $question = (string) $this->get(route('bank.statements.undo', $second))->assertOk()->getContent();
        });
        $this->assertSame([], $writes);
        $this->assertStrictMarkup($question, 'the question');
        $this->assertPageSays($question, 'Undo the statement of May 5, 2027?', '1010 Checking is then reconciled through May 3, 2027, the statement before this one.', 'It posts nothing.');

        foreach (['', str_repeat('x', 201)] as $reason) {
            $html = (string) $this->post($address, ['reason' => $reason])->assertStatus(422)->assertSee('The statement wasn\'t undone.')->getContent();
            $this->assertMatchesRegularExpression('~id="u-reason"[^>]*aria-invalid~', $html);
        }

        $this->assertSame(0, ReconciliationUndo::query()->count());
        $page = (string) $this->followRedirects($this->post($address, ['reason' => 'A line was wrong']))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'undone');
        $this->assertPageSays($page, 'The statement of May 5, 2027 is undone.', 'Undone on May 10, 2027 by', 'A line was wrong', 'What it was agreed at');
        $this->followRedirects($this->post($address, ['reason' => 'A line was wrong']))->assertOk()->assertSee('This statement was undone already.');
        $this->assertSame(1, ReconciliationUndo::query()->count());
        $this->get(route('bank.statements.undo', $second))->assertRedirect(route('bank.statements.show', $second));
        $this->get(route('bank.statements.show', [$second, 'format' => 'csv']))->assertNotFound();
        $this->assertPageSays((string) $this->get(route('bank.statements.undo', $first))->getContent(), 'is then reconciled through no date; it goes back to its start of April 30, 2027.');
        $this->assertTheBooksHold();
    }

    public function test_a_cards_closing_balance_is_what_is_owed(): void
    {
        $this->giveStart($this->startForm([], '2010'), 'card');
        [$charge] = $this->bankLines([['2027-05-04', -4200, 'CHARGE']], '2010');
        $this->explained($charge);
        $owed = -$this->bankOn('2010', '2027-05-05');
        $this->assertPageSays((string) $this->get($this->address(code: '2010'))->assertOk()->getContent(), 'Agree the card\'s statement', 'As the statement prints it, without a minus.', 'The card company owes me');

        foreach ([[$owed, false], [-$owed, true]] as [$typed, $owesMe]) {
            $query = ['end' => '2027-05-05', 'closing' => self::typedCents($typed)] + ($owesMe ? ['owes_me' => '1'] : []);
            $html = (string) $this->get($this->address($query, '2010'))->assertOk()->assertSee('Finish this statement')->getContent();
            $this->assertStrictMarkup($html, 'a card');
        }

        $off = (string) $this->get($this->address(['end' => '2027-05-05', 'closing' => self::typedCents($owed + 100)], '2010'))->assertOk()->getContent();
        $this->assertPageSays($off, '$1.00 less than', 'A charge of 1.00 that is on the statement and was not brought in.');
        $address = route('bank.reconcile.store', $this->accountId('2010'));
        $this->post($address, ['end' => '2027-05-05', 'closing' => self::typedCents($owed), 'step' => 'confirm', 'key' => md5('card')])->assertRedirect();
        $this->assertSame(-$owed, Reconciliation::query()->sole()->closing_minor);
    }

    public function test_home_the_close_page_and_the_accounts_own_pages_say_how_far(): void
    {
        $checking = $this->accountId('1010');
        [$waiting] = $this->bankLines([['2027-05-03', -4200, 'CHECK 1201']]);
        $home = (string) $this->get('/')->assertOk()->getContent();
        $this->assertPageSays($home, 'To do 1 bank line to match 1010 Checking Match the bank lines', 'Bank accounts reconciled through', '1010 Checking Not reconciled yet');
        $this->assertStringContainsString('href="'.route('bank.account', $checking).'">Match<', $home);
        $this->assertStringNotContainsString('Every bank line is matched', $home);
        $this->assertStringNotContainsString('has not been paid in', $home);
        $close = fn (): array => $this->tableRows((string) $this->get(route('close'))->assertOk()->getContent(), 'Bank and card accounts, and how far each is reconciled');
        $this->travelTo('2027-06-02 12:00:00');
        $this->assertSame([['1010 Checking', 'Not yet', 'Not reconciled Reconcile 1010 Checking']], $close());

        $this->explained($waiting);
        $statement = $this->finishStatement('1010', '2027-05-31');
        $this->assertSame([['1010 Checking', 'May 31, 2027', 'Reconciled']], $close());
        $home = (string) $this->get('/')->getContent();
        $this->assertPageSays($home, 'Bank accounts reconciled through', '1010 Checking May 31, 2027 Every bank line is matched.');
        $this->assertStringNotContainsString('to match', $home);
        $this->moneyLine('2027-06-01', -9900);

        foreach ([route('reports.ledger', ['account' => $checking]), route('accounts.edit', $checking)] as $url) {
            $page = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStrictMarkup($page, $url);
            $this->assertPageSays($page, 'At the bank', 'Outstanding', '−99.00', '1, in the books and not matched to the bank', 'Reconciled through', 'May 31, 2027', 'The report');
            $this->assertStringContainsString(route('bank.statements.show', $statement), $page);
            $this->assertStringContainsString(route('bank.account', $checking), $page);
        }

        // Closed too: it asks after the month the books are closed through.
        app(Lock::class)->close('2027-05-31');
        $this->assertSame([['1010 Checking', 'May 31, 2027', 'Reconciled']], $close());

        foreach ([route('reports.ledger', ['account' => $this->accountId('1020')]), route('accounts.edit', $this->accountId('6030')), route('accounts.card', $this->accountId('2010'))] as $url) {
            $this->assertStringNotContainsString('id="at-bank"', (string) $this->get($url)->assertOk()->getContent(), 'nothing is said of an account with no start');
        }

        $this->giveStart($this->startForm(['start_date' => '2027-05-31'], '2010'), 'card');
        $this->assertStringContainsString('id="at-bank"', (string) $this->get(route('accounts.card', $this->accountId('2010')))->assertOk()->getContent());
        $this->assertSame('Started after it', $close()[1][2]);
    }

    public function test_home_says_when_a_payment_waited_more_than_fourteen_days(): void
    {
        $this->payment(33000, '2027-05-03');
        $this->payment(21856, '2027-05-04');

        foreach ([['2027-05-17', null], ['2027-05-18', '$330.00 has not been paid in 1 payment is in Undeposited funds for 15 days, since May 3, 2027. See it, not paid in yet'], ['2027-05-20', '$548.56 has not been paid in 2 payments are in Undeposited funds, the oldest for 17 days, since May 3, 2027. See them, not paid in yet']] as [$today, $says]) {
            $this->travelTo("{$today} 12:00:00");
            $home = (string) $this->get('/')->assertOk()->getContent();
            $this->assertStrictMarkup($home, $today);
            $says === null ? $this->assertStringNotContainsString('has not been paid in', $home) : $this->assertPageSays($home, $says);
            $this->assertSame($says !== null, str_contains($home, 'href="'.route('bank.undeposited').'"'));
        }

        $this->deposit($this->depositForm([1, 2]));
        $this->assertStringNotContainsString('has not been paid in', (string) $this->get('/')->getContent());
    }

    public function test_home_says_nothing_of_the_bank_until_an_account_has_a_start(): void
    {
        $this->assertStringContainsString('id="home-bank"', (string) $this->get('/')->assertOk()->getContent());
        app(BankStarts::class)->takeOff(1, 'Given by mistake');
        $this->assertStringNotContainsString('id="home-bank"', (string) $this->get('/')->assertOk()->getContent());
        $this->assertStringNotContainsString('id="close-bank"', (string) $this->get(route('close'))->assertOk()->getContent());
    }
}
