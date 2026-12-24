<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Http\Banking\BankPages;
use App\Http\Banking\ImportForm;
use App\Http\Controllers\Banking\ImportFileController;
use App\Models\BankAccount;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * A statement file through its pages (ImportFileController; mockups/books-0.9,
 * "A statement file"): each question, the check page's five groups, what is
 * refused and in which words, and that nothing is kept of a file but while it
 * waits. What a line's group is, is the services' tests' matter.
 */
class ImportPagesTest extends TestCase
{
    use RunsOnEngines;
    use SendsBankForms;

    private const RENT = ['2027-05-03', -85000, 'CHECK 1205', '1205'];

    private const PARKING = ['2027-05-14', -750, 'NORTHGATE PARKING'];

    private const DEPOSIT = ['2027-05-05', 49500, 'DEPOSIT'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->travelTo('2027-05-20 12:00:00');
        $this->giveStart($this->startForm());
    }

    public function test_a_csv_file_from_choosing_it_to_what_came_in(): void
    {
        $entries = DB::table('ledger_entries')->count();
        $page = (string) $this->get(route('bank.import', ['account' => $this->accountId('1010')]))->assertOk()->assertSee(BankPages::limits())->getContent();
        $this->assertStrictMarkup($page, 'choose');
        $this->assertSame((string) $this->accountId('1010'), $this->formFields($page)['account']);

        $address = $this->waitingAt('1010', $this->csvFile([self::RENT, self::DEPOSIT, self::PARKING]), 'may.csv');
        $this->assertCount(1, $this->filesWaiting());
        $columns = (string) $this->get($address)->assertOk()->assertSee('Which column is which?')->getContent();
        $this->assertStrictMarkup($columns, 'columns');
        $this->assertSame(['CHECK 1205', 'May 3, 2027', '1205', '−850.00money out', ''], $this->tableRows($columns, 'The first lines of may.csv as read')[0]);
        $this->assertPageSays($columns, 'Column 1, Date', 'may.csv, ', 'for 1010 Checking. Nothing is brought in yet.', '05/03/2027,CHECK 1205,1205,-850.00');
        $this->assertSame(['date' => '1', 'format' => 'MM/DD/YYYY', 'description' => '2', 'how' => 'one', 'amount' => '4', 'out' => '', 'in' => '', 'mark' => '.', 'check' => '3', 'balance' => '', 'memo' => ''], $this->formFields($columns)['col']);

        $check = (string) $this->press($address, $columns, 'columns')->assertOk()->assertSee('Check what comes in')->getContent();
        $this->assertStrictMarkup($check, 'check');
        $this->assertPageSays($check, '3 new, ticked', '0 look like lines already here', 'New: 3 lines', 'May 3, 2027 to May 14, 2027');
        $this->assertSame(['1', '2', '3'], $this->formFields($check)['in']);
        $this->assertSame(0, BankImport::query()->count());

        // The deposit is unticked: the sixth count, a new line the person left out.
        $sent = $this->press($address, $check, 'import', ['in' => ['1', '3']]);
        $import = BankImport::query()->sole();
        $sent->assertRedirect(route('bank.imports.show', $import));
        $this->assertSame([2, 1, 3, 'may.csv'], [$import->new_count, $import->left_out_count, $import->file_lines, $import->file_name]);
        $done = (string) $this->get(route('bank.imports.show', $import))->assertOk()->assertSee('2 lines came in')->getContent();
        $this->assertStrictMarkup($done, 'done');
        $this->assertPageSays($done, 'may.csv is imported. Nothing was posted: the lines are to match.', 'New, brought in 2', 'New, left out by you 1', 'Lines in the file 3');
        $this->assertSame([], $this->filesWaiting(), 'the file is gone once it is imported');
        $this->assertSame($entries, DB::table('ledger_entries')->count(), 'nothing was posted');

        // The same form again: the first import, and nothing new.
        $again = $this->press($address, $check, 'import', ['in' => ['1', '3']])->assertRedirect(route('bank.imports.show', $import));
        $this->followRedirects($again)->assertSee('This form was sent already.');
        $this->assertSame(2, BankLine::query()->count());

        // The answers are kept, and filled in for the next file.
        $next = (string) $this->get($this->waitingAt('1010', $this->csvFile([self::DEPOSIT])))->assertOk()->getContent();
        $this->assertPageSays($next, 'Read as you answered for this account before.');
    }

    public function test_dates_that_read_two_ways_are_asked_with_both_readings_and_neither_chosen(): void
    {
        $file = "Date;Description;Amount\n02/05/2027;CHECK 1207;-120,00\n09/05/2027;ITEM FEE;-15,00\n";
        $address = $this->waitingAt('1010', $file, 'may.csv');
        $page = (string) $this->get($address)->assertOk()->assertSee('How are the dates written?')->getContent();
        $this->assertStrictMarkup($page, 'dates');
        $this->assertPageSays($page, "The first line's date is written 02/05/2027, which is", 'February 5, 2027', 'The file then runs from February 5, 2027 to September 5, 2027.', 'May 2, 2027', 'The file then runs from May 2, 2027 to May 9, 2027.', 'separated by semicolons and cents by a comma');
        $this->assertStringNotContainsString(' checked', $page);

        // Not answered: said on the choice, nothing guessed.
        $this->press($address, $page, 'dates')->assertStatus(422)->assertSee('Choose how the dates are written.')->assertSee('How are the dates written?');

        $columns = (string) $this->press($address, $page, 'dates', ['order' => 'DD/MM/YYYY'])->assertOk()->assertSee('Which column is which?')->getContent();
        $this->assertSame('DD/MM/YYYY', $this->formFields($columns)['col']['format']);
        $this->assertSame('May 2, 2027', $this->tableRows($columns, 'as read')[0][1]);
        $check = (string) $this->press($address, $columns, 'columns')->assertOk()->getContent();
        $this->press($address, $check, 'import')->assertRedirect();
        $this->assertSame(['2027-05-02', '2027-05-09'], BankLine::query()->orderBy('id')->pluck('line_date')->map(static fn (string $date): string => substr($date, 0, 10))->all());
        $this->assertSame('DD/MM/YYYY', BankAccount::query()->where('account_id', $this->accountId('1010'))->sole()->csv_answers['date_format']);

        // The answer is kept: the next such file is not asked about its dates.
        $this->get($this->waitingAt('1010', str_replace('120,00', '130,00', $file)))->assertOk()->assertSee('Which column is which?');
    }

    /** @return array<string, array{array<string, string>, string, string}> */
    public static function wrongColumns(): array
    {
        return [
            'words as the date' => [['date' => '2'], 'c-date', 'Line 2 of the file has "CHECK 1205" where you chose the date, which can\'t be read that way.'],
            'days before months' => [['format' => 'YYYY-MM-DD'], 'c-format', 'Line 2 of the file has "05/13/2027" where you chose the date, which can\'t be read that way.'],
            'words as the amount' => [['amount' => '2'], 'c-amount', 'Line 2 of the file has "CHECK 1205" where you chose the amount, which is not one.'],
            'a comma before the cents' => [['mark' => ','], 'c-mark', 'Line 2 of the file has "-850.00": its cents stand after a point.'],
            'no description' => [['description' => ''], 'c-description', 'Choose the column of the bank\'s words.'],
            'two columns, one of them missing' => [['how' => 'two', 'out' => '4'], 'c-in', 'Choose the column of money in.'],
            'one column twice' => [['how' => 'two', 'out' => '4', 'in' => '4'], 'c-in', 'Money out and money in are two columns. Choose another for one of them, or "One column".'],
        ];
    }

    /** @param array<string, string> $change */
    #[DataProvider('wrongColumns')]
    public function test_a_wrong_column_is_said_on_its_list_and_the_file_still_waits(array $change, string $field, string $words): void
    {
        $address = $this->waitingAt('1010', $this->csvFile([['2027-05-13', -85000, 'CHECK 1205', '1205'], self::DEPOSIT]));
        $page = (string) $this->get($address)->getContent();
        $col = $change + $this->formFields($page)['col'];
        $before = $this->digestOfTheBank();

        foreach (['again', 'columns', 'import'] as $button) {
            $this->assertRefused($this->press($address, $page, $button, ['col' => $col]), [$field => $words], ['The lines can\'t be read that way.'], ['col' => $col], "{$button}: {$field}");
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertCount(1, $this->filesWaiting());
        $this->press($address, $page, 'columns')->assertOk()->assertSee('Check what comes in');
    }

    public function test_reading_again_shows_the_lines_by_the_new_answers(): void
    {
        $address = $this->waitingAt('1010', "Date,Payee,Notes,Amount\n05/13/2027,ACME,INVOICE 7,-20.00\n");
        $page = (string) $this->get($address)->getContent();
        $col = $this->formFields($page)['col'];
        $again = (string) $this->press($address, $page, 'again', ['col' => ['description' => '3'] + $col])->assertOk()->assertSee('Which column is which?')->getContent();
        $this->assertSame('INVOICE 7', $this->tableRows($again, 'as read')[0][0]);
        $this->assertSame('3', $this->formFields($again)['col']['description']);
    }

    public function test_kept_answers_that_no_longer_read_the_file_are_asked_anew(): void
    {
        $this->importThroughThePages('1010', $this->csvFile([self::PARKING]));
        // The same headings, and the bank now writes the year first.
        $address = $this->waitingAt('1010', "Date,Description,Check No.,Amount\n2027-05-13,ITEM FEE,,-15.00\n");
        $page = (string) $this->get($address)->assertOk()->assertSee('Which column is which?')->getContent();
        $this->assertSame('YYYY-MM-DD', $this->formFields($page)['col']['format']);
        $this->press($address, $page, 'columns')->assertOk()->assertSee('New: 1 line');
    }

    public function test_a_cards_signs_are_asked_and_can_be_answered_again(): void
    {
        $this->giveStart($this->startForm(code: '2010'), 'the card');
        $address = $this->waitingAt('2010', $this->csvFile([['2027-05-13', 12000, 'PELLBROOK HOSTING'], ['2027-05-15', -5000, 'PAYMENT THANK YOU']]), 'card.csv');
        $columns = (string) $this->get($address)->assertOk()->getContent();
        $page = (string) $this->press($address, $columns, 'columns')->assertOk()->assertSee('How are purchases written?')->getContent();
        $this->assertStrictMarkup($page, 'signs');
        $this->assertPageSays($page, 'PELLBROOK HOSTING, 120.00 in the file, is then a charge of 120.00. Every sign is turned as it is read.', 'is then a payment or a refund of 120.00. Signs are read as written.');
        $this->assertStringNotContainsString(' checked', $page);
        $this->press($address, $page, 'purchases')->assertStatus(422)->assertSee('Choose how a purchase is written.');

        $check = (string) $this->press($address, $page, 'purchases', ['signs' => 'plus'])->assertOk()->assertSee('Check what comes in')->getContent();
        $this->assertPageSays($check, 'Every sign was turned as it was read', '−120.00charge', '50.00paid or refunded');
        $this->press($address, $check, 'signs')->assertOk()->assertSee('How are purchases written?');
        $this->press($address, $check, 'import')->assertRedirect();
        $this->assertSame([-12000, 5000], BankLine::query()->orderBy('id')->pluck('amount_minor')->map(intval(...))->all());
    }

    public function test_an_ofx_files_account_is_asked_once_and_chosen_from_several(): void
    {
        $file = $this->ofxFile($this->ofxStatement([['2027-05-03', -85000, 'CHECK 1205', 'A1']], ['balance' => 100000]), $this->ofxStatement([['2027-05-04', 115, 'INTEREST', 'S1']], ['number' => '5500124451', 'type' => 'SAVINGS']));
        $address = $this->waitingAt('1010', $file, 'all-5500124410.ofx');
        $which = (string) $this->get($address)->assertOk()->assertSee('Which account in the file?')->getContent();
        $this->assertStrictMarkup($which, 'which account');
        $this->assertPageSays($which, 'This file holds 2 accounts: which one is for 1010 Checking?', 'Checking, ending 4410', 'Savings, ending 4451');
        $this->press($address, $which, 'account')->assertStatus(422)->assertSee('Choose one of the file&#039;s accounts.', false);

        $page = (string) $this->press($address, $which, 'account', ['which' => '1'])->assertOk()->assertSee('Is this the account ending 4410?')->getContent();
        $this->assertStrictMarkup($page, 'confirm');
        $this->assertPageSays($page, 'holds 1 line from May 3, 2027 to May 3, 2027', 'The account number is not kept: only its last four digits');
        $this->assertStringNotContainsString('5500124410', $page);
        $this->assertNull(BankAccount::query()->where('account_id', $this->accountId('1010'))->first()?->file_key, 'nothing is kept before the yes');

        $check = (string) $this->press($address, $page, 'confirm')->assertOk()->assertSee('Check what comes in')->getContent();
        $this->assertPageSays($check, "The bank's balance on May 10, 2027: $1,000.00.");
        $this->assertSame('4410', BankAccount::query()->where('account_id', $this->accountId('1010'))->sole()->last_four);
        $this->press($address, $check, 'import')->assertRedirect();
        $this->assertStringNotContainsString('5500124410', (string) BankImport::query()->sole()->file_name);

        // Known now: straight to the check page, with nothing new.
        $this->get($this->waitingAt('1010', $this->ofxFile($this->ofxStatement([['2027-05-03', -85000, 'CHECK 1205', 'A1']]))))->assertOk()->assertSee('Nothing new in this file');
    }

    public function test_the_five_groups_stand_in_the_pages_order(): void
    {
        $old = $this->bankLines([['2027-05-03', -85000, 'CHECK 1205', '1205'], ['2027-05-06', -1200, 'MONTHLY FEE']]);
        $this->finishStatement('1010', '2027-05-08');
        $this->bankLines([['2027-05-12', -2000, 'CHECK TO ASHGROVE'], ['2027-05-13', -750, 'NORTHGATE PARKING'], ['2027-05-13', -750, 'NORTHGATE PARKING']]);
        $this->assertCount(2, $old);
        [$address, $html] = $this->checkPage('1010', $this->csvFile([
            ['2027-04-26', -100, 'BEFORE'], ['2027-05-07', -200, 'INSIDE'], ['2027-05-12', -2000, 'CHECK 1207'],
            ['2027-05-13', -750, 'NORTHGATE PARKING'], ['2027-05-13', -750, 'NORTHGATE PARKING'], ['2027-05-14', -300, 'A NEW ONE'],
        ]));
        $this->assertStrictMarkup($html, 'five groups');
        preg_match_all('~<p class="eyebrow">Group (\d) of 5</p><h2 id="g-[a-z_]+">([^<]*)</h2>~', $html, $groups);
        $this->assertSame(['1', '2', '3', '4', '5'], $groups[1]);
        $this->assertSame(['New: 1 line', 'Looks like a line already here: 1 line', 'Already here: 2 lines', 'Dated on or before the bank start: 1 line', 'Dated inside a reconciled statement: 1 line'], $groups[2]);
        $this->assertPageSays($html, 'Same date and amount; other words.', 'Left out: 1010 Checking starts after April 30, 2027', 'Left out: 1010 Checking is reconciled through May 8, 2027', 'from statement.csv');
        $fields = $this->formFields($html);
        $this->assertSame(['6'], $fields['in']);
        $this->assertArrayNotHasKey('alike', $fields);
        $this->assertArrayNotHasKey('anyway', $fields);

        // The look-alike and one line more than is here.
        $this->press($address, $html, 'import', ['alike' => ['3'], 'anyway' => ['4' => '2']])->assertRedirect();
        $import = BankImport::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([3, 1, 0, 1, 1, 0], array_values($this->countsOf($import)));
    }

    public function test_import_anyway_that_no_longer_holds_is_said_and_the_page_is_drawn_anew(): void
    {
        $this->bankLines([self::PARKING]);
        [$address, $html] = $this->checkPage('1010', $this->csvFile([self::PARKING]));
        $this->assertPageSays($html, 'Nothing new in this file', 'Back to 1010 Checking');
        // Meanwhile another form brings in one more line alike.
        $this->post(route('bank.lines.store'), $this->typedLine(['date' => '2027-05-14', 'held' => '1']))->assertRedirect();
        $before = $this->digestOfTheBank();
        $page = (string) $this->press($address, $html, 'import', ['anyway' => ['1' => '1']])->assertStatus(422)->getContent();
        $this->assertPageSays($page, 'Nothing was brought in.', "The account's lines like this one have changed since the page was shown.");
        $this->assertSame($before, $this->digestOfTheBank());
        $this->press($address, $page, 'import', ['anyway' => ['1' => '2']])->assertRedirect();
        $this->assertSame(3, BankLine::query()->count());
    }

    public function test_when_every_line_looks_alike_leaving_them_out_is_the_first_button(): void
    {
        $this->bankLines([self::RENT, self::DEPOSIT]);
        $address = $this->waitingAt('1010', $this->ofxFile($this->ofxStatement([['2027-05-03', -85000, 'Check', 'A1'], ['2027-05-05', 49500, 'Deposit at branch', 'A2']])), 'may.qfx');
        $check = (string) $this->press($address, (string) $this->get($address)->getContent(), 'confirm')->assertOk()->getContent();
        $this->assertPageSays($check, 'This file is in another format from the ones before it, so no line can be recognized for certain.', 'Look like lines already here: 2 lines', 'Same date and amount; came in from a CSV file.');
        $this->assertLessThan(strpos($check, 'value="import"'), strpos($check, 'value="leave"'));
        $before = $this->digestOfTheBank();
        $this->press($address, $check, 'leave')->assertRedirect(route('bank.imports'));
        $this->get(route('bank.imports'))->assertSee('Every line was left out.');
        $this->assertSame([], $this->filesWaiting());
        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_nothing_new_names_the_day_the_file_came_in_and_nothing_ticked_writes_nothing(): void
    {
        $file = $this->csvFile([self::RENT, self::PARKING]);
        $this->importThroughThePages('1010', $file);
        [$address, $html] = $this->checkPage('1010', $file);
        $this->assertPageSays($html, 'Nothing new in this file', 'This same file was imported on May 20, 2027.', '2 already here');
        $before = $this->digestOfTheBank();
        $this->press($address, $html, 'back')->assertRedirect(route('bank.account', $this->accountId('1010')));
        $this->assertSame([], $this->filesWaiting());

        [$address, $html] = $this->checkPage('1010', $file);
        $this->press($address, $html, 'import')->assertRedirect(route('bank.imports'));
        $this->get(route('bank.imports'))->assertSee('No line was ticked, so nothing was brought in, and the file is not kept.');
        $this->assertSame([], $this->filesWaiting());
        $this->assertSame($before, $this->digestOfTheBank());
        // Sent again: the file is gone, and that is said.
        $this->press($address, $html, 'import')->assertStatus(422)->assertSee('The file is no longer waiting');
    }

    public function test_cancel_puts_the_file_away_and_a_file_that_is_gone_is_said(): void
    {
        $address = $this->waitingAt('1010', $this->csvFile([self::RENT]));
        $before = $this->digestOfTheBank();
        $this->press($address, (string) $this->get($address)->getContent(), 'cancel')->assertRedirect(route('bank.import', ['account' => $this->accountId('1010')]));
        $this->assertSame([], $this->filesWaiting());
        $this->get($address)->assertNotFound()->assertSee('The file is no longer waiting')->assertSee('Read the file');
        $this->post($address, ['action' => 'columns'])->assertStatus(422)->assertSee('The file is no longer waiting');
        $this->post($address, ['action' => 'cancel'])->assertRedirect(route('bank.import'));

        // A day later the file is not read any more, and the next one chosen sweeps it away.
        $address = $this->waitingAt('1010', $this->csvFile([self::RENT]));
        $this->travelTo('2027-05-21 12:30:00');
        $this->get($address)->assertNotFound();
        $this->waitingAt('1010', $this->csvFile([self::DEPOSIT]));
        $this->assertCount(1, $this->filesWaiting());
        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_what_waits_is_encrypted_in_the_data_folder_and_only_its_giver_can_open_it(): void
    {
        $address = $this->waitingAt('1010', $this->csvFile([self::RENT]));
        $kept = (string) file_get_contents($this->dataDirectory().'/bank-import/'.$this->filesWaiting()[0]);
        $this->assertStringNotContainsString('CHECK 1205', $kept);
        $this->assertStringNotContainsString('CHECK 1205', (string) json_encode(session()->all()), 'the session holds nothing of the file');
        Gate::before(static fn (): bool => true);
        $this->actingAs(User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']));
        $this->get($address)->assertNotFound()->assertDontSee('CHECK 1205');
    }

    /** @return array<string, array{string, string, string}> */
    public static function refusedFiles(): array
    {
        $files = [];

        foreach (glob(dirname(__DIR__, 2).'/Support/LarkspurBank/files/refused-*') ?: [] as $path) {
            $files[basename($path)] = [$path];
        }

        return $files;
    }

    #[DataProvider('refusedFiles')]
    public function test_each_refused_file_says_why_on_the_file_and_nothing_is_kept(string $path): void
    {
        $before = $this->digestOfTheBank();
        $page = (string) $this->chooseFile('1010', (string) file_get_contents($path), basename($path))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($page, basename($path));
        $this->assertPageSays($page, BankImports::tidyName(basename($path))." wasn't read.", ImportFileController::NOTHING_KEPT);
        $this->assertMatchesRegularExpression('~<a href="#i-file">[^<]{20,}</a>~', $page);
        $this->assertStringContainsString('id="i-file-error"', $page);
        $this->assertSame((string) $this->accountId('1010'), $this->formFields($page)['account'], 'the account stays chosen');
        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertSame([], $this->filesWaiting());
    }

    public function test_a_file_of_another_account_or_none_or_too_large_is_refused(): void
    {
        $this->giveStart($this->startForm(code: '2010'), 'the card');
        $this->importFile('2010', $this->ofxFile($this->ofxStatement([['2027-05-04', -12000, 'HOSTING', 'C1']], ['card' => true])));
        $before = $this->digestOfTheBank();
        $offer = route('bank.import.offer');
        $id = (string) $this->accountId('1010');

        $this->post($offer, [])->assertStatus(422)->assertSee('Choose the account the file is for.')->assertSee('Choose a statement file.');
        $this->post($offer, ['account' => $id])->assertStatus(422)->assertSee('Choose a statement file.');
        $this->chooseFile('1010', $this->ofxFile($this->ofxStatement([['2027-05-05', -100, 'X', 'C2']], ['card' => true])))->assertStatus(422)->assertSee('is a bank account');
        $this->chooseFile('1020', $this->csvFile([self::RENT]))->assertStatus(422)->assertSee('has no bank start yet')->assertSee('id="i-account-error"', false);
        $this->chooseFile('6030', $this->csvFile([self::RENT]))->assertStatus(422)->assertSee('Choose a bank or card account');
        $this->chooseFile('1010', '')->assertStatus(422);
        $this->chooseFile('1010', str_repeat("05/03/2027,X,,1.00\n", 280000))->assertStatus(422)->assertSee('This file is over 5 MB');
        $this->assertSame([], $this->filesWaiting());
        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_a_form_cut_short_brings_nothing_in(): void
    {
        [$address, $html] = $this->checkPage('1010', $this->csvFile([self::RENT, self::PARKING]));
        $before = $this->digestOfTheBank();
        $page = (string) $this->press($address, $html, 'import', ['end' => null])->assertStatus(422)->getContent();
        $this->assertPageSays($page, "This page's form did not arrive whole, so nothing was brought in");
        $this->assertSame(['1', '2'], $this->formFields($page, $address)['in'], 'new lines are ticked again: what was ticked is not known');
        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertCount(1, $this->filesWaiting());
    }

    public function test_a_long_file_draws_no_more_boxes_than_a_form_can_hold_and_brings_in_the_rest(): void
    {
        $lines = array_map(static fn (int $n): array => ['2027-05-13', -100 - $n, "LINE {$n}"], range(1, 900));
        [$address, $html] = $this->checkPage('1010', $this->csvFile($lines));
        $this->assertPageSays($html, 'New: 900 lines', '500 lines more, all new, come in as well');
        $fields = $this->formFields($html, $address);
        $this->assertCount(400, $fields['in']);
        $this->assertSame('1-400', $fields['drawn']);
        $this->press($address, $html, 'import', ['in' => array_slice($fields['in'], 1)])->assertRedirect();
        $this->assertSame([899, 1], [BankImport::query()->sole()->new_count, BankImport::query()->sole()->left_out_count]);
    }

    public function test_long_numbers_in_the_banks_words_are_shown_by_their_last_four_on_every_step(): void
    {
        $number = '4111222233334444';
        $address = $this->waitingAt('1010', $this->csvFile([['2027-05-13', -750, "CARD {$number} PARKING"]]));
        $columns = (string) $this->get($address)->assertOk()->assertSee('4444')->getContent();
        $check = (string) $this->press($address, $columns, 'columns')->assertOk()->assertSee('4444')->getContent();
        $this->press($address, $check, 'import')->assertRedirect();
        $line = BankLine::query()->sole();
        $this->assertStringContainsString($number, $line->description, 'the line keeps the bank\'s text');
        $account = $this->accountId('1010');
        $pages = ['columns' => $columns, 'check' => $check];

        foreach (['import' => route('bank.imports.show', 1), 'to match' => route('bank.account', $account), 'all' => route('bank.account.lines', $account), 'csv' => route('bank.account.lines', [$account, 'format' => 'csv'])] as $name => $url) {
            $pages[$name] = (string) $this->get($url)->assertOk()->getContent();
        }

        $this->explained($line);
        $pages['matched'] = (string) $this->get(route('bank.account.matched', $account))->assertOk()->getContent();
        $pages['take off'] = (string) $this->get(route('bank.imports.take-off', 1))->assertOk()->getContent();

        foreach ($pages as $name => $html) {
            $this->assertStringNotContainsString($number, $html, $name);
            $this->assertStringContainsString('4444', $html, $name);
        }
    }

    public function test_line_numbers_are_packed_and_read_back(): void
    {
        $this->assertSame('1-3,7,9-10', ImportForm::packed([3, 1, 2, 9, 7, 10]));
        $this->assertSame('', ImportForm::packed([]));
    }
}
