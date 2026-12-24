<?php

namespace Tests\Feature\Banking;

use App\Models\BankImport;
use App\Models\BankImportRemoval;
use App\Models\BankLine;
use App\Models\LedgerLine;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * A typed line, the imports, and an account's bank lines through their pages
 * (TypedLinesController, ImportsController, AccountLinesController;
 * mockups/books-0.9). The rules are the services' own tests'.
 */
class BankLinePagesTest extends TestCase
{
    use RunsOnEngines;
    use SendsBankForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
    }

    public function test_a_line_is_typed_once_and_another_can_follow(): void
    {
        $page = (string) $this->get(route('bank.lines.create'))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'type a line');
        $account = $this->accountId('1010');
        $this->post(route('bank.lines.store'), $this->typedLine() + ['action' => 'add'])->assertRedirect(route('bank.account', $account));
        $this->get(route('bank.account', $account))->assertOk()->assertSee('The line is added.')->assertSee('NORTHGATE PARKING');
        $line = BankLine::query()->sole();
        $this->assertSame([-750, 'NORTHGATE PARKING', '2027-05-04'], [$line->amount_minor, $line->description, substr($line->line_date, 0, 10)]);

        // The same form again is not asked about itself: it did it once.
        $this->followRedirects($this->post(route('bank.lines.store'), $this->typedLine() + ['action' => 'add']))->assertOk()->assertSee('The line was added once.');
        $this->post(route('bank.lines.store'), $this->typedLine(['key' => md5('next'), 'way' => 'in', 'amount' => '1.15', 'words' => 'Interest']) + ['action' => 'another'])->assertRedirect(route('bank.lines.create', ['account' => $account]));
        $this->get(route('bank.lines.create', ['account' => $account]))->assertOk()->assertSee('The line is added.');
        $this->assertSame([-750, 115], BankLine::query()->orderBy('id')->pluck('amount_minor')->map(intval(...))->all());
    }

    public function test_a_line_like_one_already_here_is_asked_about_first(): void
    {
        $this->bankLines([['2027-05-04', -750, 'NORTHGATE PARKING']]);

        foreach (['NORTHGATE PARKING' => 2, 'Parking, by hand' => 3] as $words => $count) {
            $form = $this->typedLine(['key' => md5($words), 'words' => $words]);
            $before = $this->digestOfTheBank();
            $page = (string) $this->post(route('bank.lines.store'), $form + ['action' => 'another'])->assertOk()->assertSee('Is this a second line?')->getContent();
            $this->assertStrictMarkup($page, 'a second line');
            $this->assertPageSays($page, 'Already here: NORTHGATE PARKING, May 4, 2027, −7.50, from statement.csv.');
            $this->assertSame($before, $this->digestOfTheBank(), 'asking writes nothing');
            $kept = $this->formFields((string) $this->post(route('bank.lines.store'), $this->formFields($page) + ['step' => 'edit'])->assertOk()->getContent());
            $this->assertSame($words, $kept['words']);
            $this->post(route('bank.lines.store'), $this->formFields($page) + ['step' => 'confirm'])->assertRedirect(route('bank.lines.create', ['account' => $this->accountId('1010')]));
            $this->assertSame($count, BankLine::query()->count());
        }
    }

    /** @return array<string, array{array<string, string>, string, string}> */
    public static function refusedLines(): array
    {
        return [
            'no account' => [['account' => ''], 'y-account', 'Choose the account the line is on.'],
            'no direction' => [['way' => ''], 'y-way', 'Choose which way the money went.'],
            'a minus' => [['amount' => '-7.50'], 'y-amount', 'Type the amount without a minus'],
            'no amount' => [['amount' => 'lots'], 'y-amount', 'read as an amount'],
            'zero' => [['amount' => '0.00'], 'y-amount', '0.00'],
            'no words' => [['words' => ''], 'y-words', 'words'],
            'no such date' => [['date' => '2027-02-31'], 'y-date', 'date'],
            'after today' => [['date' => '2027-05-11'], 'y-date', 'after'],
            'before the start' => [['date' => '2027-04-30'], 'y-date', 'already holds this line'],
            'a long check number' => [['check' => str_repeat('1', 101)], 'y-check', 'check'],
        ];
    }

    /** @param array<string, string> $change */
    #[DataProvider('refusedLines')]
    public function test_each_refusal_is_on_its_field_and_changes_nothing(array $change, string $field, string $says): void
    {
        $before = $this->digestOfTheBank();
        $page = (string) $this->post(route('bank.lines.store'), $this->typedLine($change) + ['action' => 'add'])->assertStatus(422)->getContent();
        $this->assertStrictMarkup($page, $field);
        $this->assertSame(1, substr_count($page, "id=\"{$field}-error\""), $field);
        $this->assertPageSays($page, "The line wasn't added.", $says);
        $kept = $this->formFields($page);

        foreach ($this->typedLine($change) as $name => $value) {
            $this->assertSame($value, $kept[$name], $name);
        }

        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_a_line_in_a_reconciled_statement_and_one_on_an_account_not_started_are_refused(): void
    {
        $this->bankLines([['2027-05-03', -85000, 'CHECK 1205', '1205']]);
        $this->finishStatement('1010', '2027-05-08');
        $before = $this->digestOfTheBank();
        $this->post(route('bank.lines.store'), $this->typedLine() + ['action' => 'add'])->assertStatus(422)->assertSee('id="y-date-error"', false);
        $this->post(route('bank.lines.store'), $this->typedLine(code: '1020') + ['action' => 'add'])->assertStatus(422)->assertSee('id="y-account-error"', false);
        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_the_imports_and_taking_one_off_with_its_reason(): void
    {
        $this->get(route('bank.imports'))->assertOk()->assertSee('Nothing has been brought in yet.');
        $this->importThroughThePages('1010', $this->csvFile([['2027-05-03', -85000, 'CHECK 1205', '1205'], ['2027-05-14', 49500, 'DEPOSIT']]), 'may.csv', ['in' => ['1']]);
        $this->post(route('bank.lines.store'), $this->typedLine() + ['action' => 'add'])->assertRedirect();
        $page = (string) $this->get(route('bank.imports'))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'imports');
        $rows = $this->tableRows($page, 'the newest first');
        $this->assertStringStartsWith('Typed by hand', $rows[0][0]);
        $this->assertStringStartsWith('may.csv', $rows[1][0]);
        $this->assertSame(['1010 Checking', 'May 3, 2027 to May 14, 2027', 'May 10, 2027', '1', '1'], array_slice($rows[1], 1, 5));

        $address = route('bank.imports.take-off', 1);
        $question = (string) $this->get($address)->assertOk()->assertSee('Take this line off')->getContent();
        $this->assertStrictMarkup($question, 'take off');
        $before = $this->digestOfTheBank();
        $this->assertRefused($this->post($address, ['reason' => '']), ['o-reason' => 'Say why the import is taken off.'], ["The import wasn't taken off."], ['reason' => ''], 'no reason');
        $this->post($address, ['reason' => str_repeat('x', 201)])->assertStatus(422)->assertSee('id="o-reason-error"', false);
        $this->assertSame($before, $this->digestOfTheBank());

        $this->post($address, ['reason' => 'The wrong account'])->assertRedirect(route('bank.imports.show', 1));
        $this->get(route('bank.imports.show', 1))->assertOk()->assertSee('may.csv is taken off.')->assertSee('The wrong account')->assertDontSee('Take it off');
        $this->followRedirects($this->post($address, ['reason' => 'Again']))->assertSee('was taken off already.');
        $this->get($address)->assertRedirect(route('bank.imports.show', 1));
        $this->assertSame(['The wrong account'], BankImportRemoval::query()->pluck('reason')->all());
        $this->assertSame(2, BankLine::query()->count(), 'its line stays');
        $this->get(route('bank.account', $this->accountId('1010')))->assertDontSee('CHECK 1205')->assertSee('NORTHGATE PARKING');
        $this->get(route('bank.imports'))->assertSee('Taken off');
    }

    public function test_an_import_with_a_matched_line_stays_and_names_it(): void
    {
        [$one] = $this->bankLines([['2027-05-03', -85000, 'CHECK 1205', '1205'], ['2027-05-04', -750, 'PARKING']]);
        $this->explained($one);
        $before = $this->digestOfTheBank();
        $address = route('bank.imports.take-off', BankImport::query()->sole());

        foreach ([$this->get($address)->assertOk(), $this->post($address, ['reason' => ''])->assertStatus(422)] as $response) {
            $page = (string) $response->getContent();
            $this->assertPageSays($page, 'This import cannot be taken off now.', 'Back to imports');
            $this->assertCount(1, $this->tableRows($page, 'The matched lines'));
            $this->assertStringNotContainsString('Say why', $page);
        }

        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_an_accounts_lines_to_match_matched_and_all_with_the_banks_balance(): void
    {
        $account = $this->accountId('1010');
        $this->get(route('bank.account', $account))->assertOk()->assertSee('Nothing to match');
        $this->get(route('bank.account.matched', $account))->assertOk()->assertSee('Nothing is matched yet');
        $lines = $this->bankLines([['2027-05-03', -30000, 'CHECK 1205', '1205'], ['2027-05-04', -20000, 'SECOND HALF'], ['2027-05-05', 49500, 'DEPOSIT'], ['2027-05-06', -750, 'PARKING']]);
        $rent = $this->moneyLine('2027-05-02', -50000);
        $this->makeMatch($this->matchForm([$lines[0], $lines[1]], [$rent]));

        $open = (string) $this->get(route('bank.account', $account))->assertOk()->getContent();
        $this->assertStrictMarkup($open, 'to match');
        $this->assertPageSays($open, 'To match (2)', '2 bank lines', 'Bank lines are kept from after the bank start of April 30, 2027');
        $this->assertSame(2, substr_count($open, '<p class="m-label">The bank&#039;s line</p>'));
        $this->assertLessThan(strpos($open, 'PARKING'), strpos($open, 'DEPOSIT'));
        // Nothing here matches, confirms or records yet.
        $this->assertStringNotContainsString('<form method="post"', substr($open, (int) strpos($open, '<main')));

        $matched = (string) $this->get(route('bank.account.matched', $account))->assertOk()->getContent();
        $this->assertStrictMarkup($matched, 'matched');
        [$row] = $this->tableRows($matched, 'Matched bank lines');
        $entry = LedgerLine::query()->with('entry')->findOrFail($rent->id)->entry;
        $this->assertSame([$entry->number, '−500.00'], [$row[1], $row[3]]);
        $this->assertStringContainsString(route('journal.entry', $entry), $matched);
        $this->assertStringStartsWith('Matched', $row[2]);
        $this->assertPageSays($matched, '1 match, 2 bank lines.');

        $start = $this->booksOn('1010', '2027-04-30');
        $all = (string) $this->get(route('bank.account.lines', $account))->assertOk()->getContent();
        $this->assertStrictMarkup($all, 'all lines');
        $rows = $this->tableRows($all, 'with the running balance');
        $balances = [];

        foreach ([-30000, -20000, 49500, -750] as $amount) {
            $balances[] = self::plainCents($start += $amount);
        }

        $this->assertSame($balances, array_column($rows, 4));
        $this->assertSame(['Matched '.$entry->number, 'Matched '.$entry->number, 'To match', 'To match'], array_column($rows, 2));
        $this->assertSame(array_slice($balances, 2), array_column($this->tableRows((string) $this->get(route('bank.account.lines', [$account, 'show' => 'to-match']))->assertOk()->getContent(), 'with the running balance'), 4), 'the balance counts the lines left out');
        $this->get(route('bank.account.lines', [$account, 'from' => '2027-05-09', 'to' => '2027-05-01']))->assertStatus(422)->assertSee('id="a-from-error"', false);

        $csv = $this->get(route('bank.account.lines', [$account, 'format' => 'csv']))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString('2027-05-05,DEPOSIT,,To match,,495.00,', (string) $csv);
        foreach (['bank.account', 'bank.account.matched', 'bank.account.lines'] as $name) {
            $this->get(route($name, $this->accountId('6030')))->assertNotFound();
            $this->get(route($name, $this->accountId('1020')))->assertRedirect(route('bank'));
        }
    }

    public function test_a_long_list_goes_over_to_a_second_page(): void
    {
        $this->bankLines(array_map(static fn (int $n): array => ['2027-05-04', -100 - $n, "LINE {$n} END"], range(1, 103)));
        $account = $this->accountId('1010');
        $first = (string) $this->get(route('bank.account', $account))->assertOk()->getContent();
        $this->assertPageSays($first, 'Lines 1 to 100 of 103.', 'Page 2');
        $second = (string) $this->get(route('bank.account', [$account, 'page' => 2]))->assertOk()->assertSee('LINE 103 END')->getContent();
        $this->assertSame(3, substr_count($second, 'class="m-label"'));
        $this->get(route('bank.imports.show', [1, 'page' => 2]))->assertOk()->assertSee('LINE 101 END');
        $this->get(route('bank.account', [$account, 'page' => 99]))->assertOk()->assertSee('LINE 103 END');
    }
}
